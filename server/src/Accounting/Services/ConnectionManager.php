<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Ledger\Accounting\Jobs\RefreshAccountingReference;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Models\Setting;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * A company's connection to an accounting system, from "Connect" to "Disconnect": the
 * authorisation, which organisation it reaches, its tokens and what state it is in.
 */
class ConnectionManager
{
    /** Where in the console the browser lands after the provider's callback. */
    public const DEFAULT_REDIRECT = '/ledger/settings/accounting-sync';

    /** How long to wait on the provider when it says "slow down" without saying for how long. */
    public const DEFAULT_WAIT_MINUTES = 15;

    /** A token refresh holds its lock at most this long. */
    protected const REFRESH_LOCK_SECONDS = 30;

    /** How long a caller waits for someone else's refresh of the same token to finish. */
    protected int $refreshWaitSeconds = 10;

    public function __construct(
        protected AccountingProviderRegistry $providers,
        protected OAuthStateService $states,
        protected SyncQueue $queue,
    ) {
    }

    /**
     * Start connecting a company to a provider. Returns the URL to send the user's browser to.
     *
     * @param string|null $redirectTo a console path to come back to (default: the Accounting sync page)
     *
     * @throws AccountingSyncException when the provider is not installed, or has no app credentials yet
     */
    public function startAuthorization(string $provider, string $companyUuid, ?string $userUuid = null, ?string $redirectTo = null): string
    {
        $instance = $this->provider($provider);
        if (!$instance->isConfigured()) {
            throw AccountingSyncException::giveUp($instance->label() . ' is not set up on this instance yet. An administrator has to add its app credentials first.', 'not_configured');
        }

        $state = $this->states->issue($provider, $companyUuid, $userUuid, static::consolePath($redirectTo));

        return $instance->authorizeUrl($state, $this->redirectUri($provider));
    }

    /**
     * Finish an authorisation from what the provider sent to the callback.
     *
     * One organisation connects at once. Several leave the connection `pending` until the user
     * picks one, unless the connection already has records linked to one of them: then that one
     * is connected again. An authorisation that does not reach the organisation a connection's
     * records are linked to is refused, and the connection stays as it was.
     *
     * @param array<string, mixed> $query      the callback's query parameters
     * @param string|null          $redirectTo set to the console path the state carried, as soon as the
     *                                         state is accepted, so the caller has it even when this throws
     *
     * @throws AccountingSyncException with a message for the user
     */
    public function completeAuthorization(string $provider, array $query, ?string &$redirectTo = null): AccountingConnection
    {
        $state = $this->states->consume(is_string($query['state'] ?? null) ? $query['state'] : null, $provider);
        if (!$state) {
            throw AccountingSyncException::giveUp('This connection request has expired or was already used. Start again from Accounting sync.', 'invalid_state');
        }
        $redirectTo = $state->redirect_to;
        $instance   = $this->provider($provider);

        try {
            $result = $instance->handleCallback($query, $this->redirectUri($provider));
        } catch (AccountingSyncException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AccountingSyncException(new SyncError(SyncError::GIVE_UP, $e->getMessage() ?: $instance->label() . ' did not complete the connection.', 'callback_failed'), $e);
        }

        $tenants = array_values($result->tenants);
        if ($tenants === []) {
            throw AccountingSyncException::giveUp($instance->label() . ' returned no organisation to connect.', 'no_tenants');
        }

        $connection = AccountingConnection::query()->where('company_uuid', $state->company_uuid)->where('provider', $provider)->first()
            ?? new AccountingConnection(['company_uuid' => $state->company_uuid, 'provider' => $provider]);
        $linked     = $this->linkedOrganisation($connection);
        $chosen     = count($tenants) === 1 ? $tenants[0] : collect($tenants)->first(fn (Tenant $tenant) => $tenant->id === $linked);
        if ($linked !== null && $chosen?->id !== $linked) {
            throw $this->anotherOrganisation($connection);
        }

        $credential                    = AccountingCredentials::storeTokens($state->company_uuid, $provider, $result->tokens);
        $connection->credential_uuid   = $credential->uuid;
        $connection->connected_by_uuid = $state->user_uuid ?? $connection->connected_by_uuid;

        if ($chosen) {
            return $this->connect($connection, $chosen);
        }

        $connection->forceFill([
            'status'          => AccountingConnection::STATUS_PENDING,
            'pending_tenants' => array_map(fn (Tenant $tenant) => $tenant->toArray(), $tenants),
            'last_error'      => null,
            'last_error_at'   => null,
        ])->save();

        return $connection;
    }

    /**
     * Pick the organisation for a connection whose authorisation returned several.
     *
     * @throws AccountingSyncException when the connection is not waiting for a choice, or the organisation was not offered
     */
    public function selectTenant(AccountingConnection $connection, string $tenantId): AccountingConnection
    {
        $tenant = collect((array) $connection->pending_tenants)->first(fn ($tenant) => (string) data_get($tenant, 'id') === $tenantId);
        if ($connection->status !== AccountingConnection::STATUS_PENDING || !$tenant) {
            throw AccountingSyncException::giveUp('That organisation is not one this connection can use. Connect again to choose from the current list.', 'unknown_tenant');
        }

        $linked = $this->linkedOrganisation($connection);
        if ($linked !== null && $linked !== $tenantId) {
            throw $this->anotherOrganisation($connection);
        }

        return $this->connect($connection, Tenant::fromArray((array) $tenant));
    }

    /**
     * End a connection. The provider is told, the tokens are deleted and open jobs cancelled;
     * the row stays as `disconnected`, with its links and mappings, so reconnecting the same
     * organisation carries on where it stopped.
     *
     * @param bool $reset also delete the links, mappings, cached lists and open jobs, so a
     *                    different organisation can be connected afterwards
     */
    public function disconnect(AccountingConnection $connection, bool $reset = false): AccountingConnection
    {
        try {
            if ($connection->credential && $this->providers->has($connection->provider)) {
                if ($connection->credential->isExpiring()) {
                    // The provider usually needs a live token to revoke. A refresh that fails here
                    // only means there is nothing left to revoke.
                    $this->renew($connection, false);
                }
                $this->providers->get($connection->provider)->disconnect($connection);
            }
        } catch (\Throwable $e) {
            Log::channel('ledger')->warning('[Accounting sync] The provider could not be told about a disconnect.', ['connection' => $connection->public_id, 'provider' => $connection->provider, 'error' => $e->getMessage()]);
        }

        AccountingCredentials::forgetTokens($connection->company_uuid, $connection->provider);
        $connection->unsetRelation('credential');

        if ($reset) {
            AccountingSyncJob::query()->where('connection_uuid', $connection->uuid)->whereIn('state', AccountingSyncJob::OPEN_STATES)->forceDelete();
            AccountingLink::query()->where('connection_uuid', $connection->uuid)->forceDelete();
            AccountingMapping::query()->where('connection_uuid', $connection->uuid)->forceDelete();
            AccountingReference::query()->where('connection_uuid', $connection->uuid)->forceDelete();
            // Everything below described the organisation that is being let go.
            $connection->forceFill([
                'external_id'    => null,
                'external_name'  => null,
                'country'        => null,
                'currency'       => null,
                'provider_state' => null,
                'last_synced_at' => null,
                'last_pulled_at' => null,
            ]);
        } else {
            $this->queue->cancelOpen($connection);
        }

        $connection->forceFill([
            'status'          => AccountingConnection::STATUS_DISCONNECTED,
            'credential_uuid' => null,
            'pending_tenants' => null,
            'paused_until'    => null,
            'last_error'      => null,
            'last_error_at'   => null,
        ])->save();

        return $connection;
    }

    /**
     * Stop sending for now. What is queued, and what is queued while paused, waits for `resume()`.
     *
     * @throws AccountingSyncException when the connection is not connected
     */
    public function pause(AccountingConnection $connection): AccountingConnection
    {
        if ($connection->status !== AccountingConnection::STATUS_CONNECTED) {
            throw AccountingSyncException::giveUp('Only a connected connection can be paused.', 'not_connected');
        }

        $connection->forceFill(['status' => AccountingConnection::STATUS_PAUSED])->save();

        return $connection;
    }

    /**
     * Carry on after `pause()`. The next sweep sends what waited.
     *
     * @throws AccountingSyncException when the connection is not paused
     */
    public function resume(AccountingConnection $connection): AccountingConnection
    {
        if ($connection->status !== AccountingConnection::STATUS_PAUSED) {
            throw AccountingSyncException::giveUp('Only a paused connection can be resumed.', 'not_paused');
        }

        $connection->forceFill(['status' => AccountingConnection::STATUS_CONNECTED])->save();

        return $connection;
    }

    /**
     * The provider no longer accepts the tokens: nothing is sent until the user connects again.
     * Open jobs are held (they go when the connection is back), and the people who chose to
     * hear about it are told, at most once a day.
     */
    public function markNeedsReconnect(AccountingConnection $connection, string $message): AccountingConnection
    {
        $connection->forceFill([
            'status'        => AccountingConnection::STATUS_NEEDS_RECONNECT,
            'last_error'    => $message,
            'last_error_at' => now(),
        ])->save();

        $this->queue->hold($connection);
        $this->notify($connection, AccountingSyncNeedsAttention::REASON_RECONNECT, $message);

        return $connection;
    }

    /**
     * Tell the people who chose to hear about it that a connection needs a look. At most once a
     * day per connection, whatever the reason. Returns whether anything was sent.
     *
     * @param string $reason one of `AccountingSyncNeedsAttention::REASON_*`
     */
    public function notify(AccountingConnection $connection, string $reason, string $message): bool
    {
        if ($connection->last_notified_at && $connection->last_notified_at->gt(now()->subDay())) {
            return false;
        }

        try {
            NotificationRegistry::notify(AccountingSyncNeedsAttention::class, $connection, [
                'reason'   => $reason,
                'message'  => $message,
                'provider' => $this->providers->has($connection->provider) ? $this->providers->get($connection->provider)->label() : $connection->provider,
            ]);
        } catch (\Throwable $e) {
            Log::channel('ledger')->warning('[Accounting sync] A notification could not be sent.', ['connection' => $connection->public_id, 'error' => $e->getMessage()]);
        }

        $connection->forceFill(['last_notified_at' => now()])->save();

        return true;
    }

    /**
     * The connection's token credential, refreshed first when its access token is about to run
     * out. Also sets `$connection->credential`, which is what a provider reads.
     *
     * @throws AccountingSyncException when there are no tokens, or the refresh failed (a
     *                                 reauthorise-class failure also marks the connection `needs_reconnect`)
     */
    public function freshCredential(AccountingConnection $connection): AccountingCredential
    {
        $credential = $connection->credential;
        if (!$credential) {
            throw AccountingSyncException::reauthorise('This connection has no tokens. Connect it again.', 'no_tokens');
        }

        return $credential->isExpiring() ? $this->renew($connection) : $credential;
    }

    /**
     * Refresh a connection's tokens now, whether or not they are about to run out (the daily
     * command does this so refresh tokens do not lapse on a quiet connection).
     *
     * @throws AccountingSyncException as `freshCredential()`
     */
    public function refreshCredential(AccountingConnection $connection): AccountingCredential
    {
        if (!$connection->credential) {
            throw AccountingSyncException::reauthorise('This connection has no tokens. Connect it again.', 'no_tokens');
        }

        return $this->renew($connection);
    }

    /**
     * Say what kind of failure an exception is: its own answer when Ledger or the provider threw
     * an `AccountingSyncException`, else the provider's `classify()`.
     */
    public function classify(AccountingConnection $connection, \Throwable $e): SyncError
    {
        if ($e instanceof AccountingSyncException) {
            return $e->error;
        }

        try {
            return $this->provider($connection->provider)->classify($e);
        } catch (\Throwable) {
            return SyncError::retry($e->getMessage() ?: class_basename($e));
        }
    }

    /**
     * Classify a failure and do what it means for the connection as a whole: `reauthorise` marks
     * it `needs_reconnect`, `wait` keeps everything back until the time the provider gave.
     */
    public function failed(AccountingConnection $connection, \Throwable $e): SyncError
    {
        $error = $this->classify($connection, $e);

        if ($error->class === SyncError::REAUTHORISE) {
            $this->markNeedsReconnect($connection, $error->message);
        }

        if ($error->class === SyncError::WAIT) {
            $until = $error->retryAt ? Carbon::instance($error->retryAt) : null;
            $connection->forceFill([
                'paused_until'  => $until && $until->isFuture() ? $until : now()->addMinutes(static::DEFAULT_WAIT_MINUTES),
                'last_error'    => $error->message,
                'last_error_at' => now(),
            ])->save();
        }

        return $error;
    }

    /**
     * The redirect URI a provider registers and Ledger sends: `{base}/ledger/accounting/{provider}/callback`.
     */
    public function redirectUri(string $provider): string
    {
        return $this->redirectBase() . '/' . trim((string) config('ledger.api.routing.prefix', 'ledger'), '/') . '/accounting/' . $provider . '/callback';
    }

    /**
     * The public origin of this API, read the way core's sign-in reads it: the `oauth.redirect_base`
     * system setting, then the `oauth.redirect_base` config (`OAUTH_REDIRECT_BASE`), then `APP_URL`.
     */
    public function redirectBase(): string
    {
        $stored = Setting::lookup('system.oauth', []);
        $base   = is_array($stored) ? ($stored['redirect_base'] ?? null) : null;

        foreach ([$base, config('oauth.redirect_base'), config('app.url')] as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return rtrim($candidate, '/');
            }
        }

        return '';
    }

    /**
     * A path inside the console, or null: the callback only ever redirects to the console, never
     * to an address someone put in the request.
     */
    public static function consolePath(?string $path): ?string
    {
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\\\\\s]/', $path)) {
            return null;
        }

        return $path;
    }

    /**
     * @throws AccountingSyncException when no provider is registered under the key
     */
    protected function provider(string $key): AccountingProvider
    {
        if (!$this->providers->has($key)) {
            throw AccountingSyncException::giveUp("No accounting provider is installed as [{$key}].", 'unknown_provider');
        }

        return $this->providers->get($key);
    }

    /**
     * Make a connection live on one organisation, release what was held while it was away, and
     * fetch the provider's lists for the mapping screen in the background.
     */
    protected function connect(AccountingConnection $connection, Tenant $tenant): AccountingConnection
    {
        $same = $connection->external_id === $tenant->id;

        $connection->forceFill([
            'status'           => AccountingConnection::STATUS_CONNECTED,
            'external_id'      => $tenant->id,
            'external_name'    => $tenant->name,
            'country'          => $tenant->country ?? ($same ? $connection->country : null),
            'currency'         => $tenant->currency ?? ($same ? $connection->currency : null),
            'pending_tenants'  => null,
            'connected_at'     => now(),
            'paused_until'     => null,
            'last_error'       => null,
            'last_error_at'    => null,
            'last_notified_at' => null,
        ])->save();

        $this->queue->releaseHeld($connection);
        Bus::dispatch(new RefreshAccountingReference($connection->uuid));

        return $connection;
    }

    /**
     * The organisation a connection's records are linked to, or null when it has none linked
     * (then it is free to connect any organisation).
     */
    protected function linkedOrganisation(AccountingConnection $connection): ?string
    {
        if (!$connection->exists || empty($connection->external_id) || !$connection->links()->exists()) {
            return null;
        }

        return $connection->external_id;
    }

    protected function anotherOrganisation(AccountingConnection $connection): AccountingSyncException
    {
        $name = $connection->external_name ?: $connection->external_id;

        return AccountingSyncException::giveUp("This connection is linked to {$name}. Connect that organisation again, or disconnect and reset to use a different one.", 'different_organisation');
    }

    /**
     * Refresh under a lock, so two workers never spend the same refresh token: the second one
     * waits, then finds the tokens already renewed and uses those.
     */
    protected function renew(AccountingConnection $connection, bool $markOnFailure = true): AccountingCredential
    {
        $credential = $connection->credential;
        $before     = $credential->refreshed_at?->getTimestamp();

        try {
            return Cache::lock('ledger:accounting:refresh:' . $credential->uuid, static::REFRESH_LOCK_SECONDS)->block($this->refreshWaitSeconds, function () use ($connection, $credential, $before, $markOnFailure) {
                $credential->refresh();
                if ($credential->refreshed_at?->getTimestamp() !== $before) {
                    return $credential;
                }

                try {
                    $tokens = $this->provider($connection->provider)->refresh($credential);
                } catch (\Throwable $e) {
                    $error = $markOnFailure ? $this->failed($connection, $e) : $this->classify($connection, $e);

                    throw $e instanceof AccountingSyncException ? $e : new AccountingSyncException($error, $e);
                }

                $credential->applyTokenSet($tokens)->save();

                return $credential;
            });
        } catch (LockTimeoutException $e) {
            throw new AccountingSyncException(SyncError::retry('The tokens are being refreshed. Trying again shortly.', 'refresh_busy'), $e);
        }
    }
}
