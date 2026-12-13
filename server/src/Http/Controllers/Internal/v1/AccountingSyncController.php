<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Ledger › Settings › Accounting sync: the providers installed, the company's connection to
 * each, and its options.
 *
 *   GET  ledger/int/v1/accounting/providers
 *   GET  ledger/int/v1/accounting/providers/{provider}/app-credentials      (instance admin)
 *   PUT  ledger/int/v1/accounting/providers/{provider}/app-credentials      (instance admin)
 *   POST ledger/int/v1/accounting/connections/{provider}/connect
 *   POST ledger/int/v1/accounting/connections/{id}/select-tenant
 *   POST ledger/int/v1/accounting/connections/{id}/disconnect | pause | resume
 *   GET  ledger/int/v1/accounting/connections/{id}/settings
 *   PUT  ledger/int/v1/accounting/connections/{id}/settings
 *
 * Mappings and cached lists are in AccountingSyncMappingController; the log, backfill, "Sync now"
 * and record status in AccountingSyncJobController.
 */
class AccountingSyncController extends AccountingSyncBaseController
{
    protected const READS = ['providers', 'settings'];

    protected const ADMIN_ONLY = ['appCredentials', 'saveAppCredentials'];

    public function __construct(protected AccountingProviderRegistry $providers, protected ConnectionManager $connections)
    {
    }

    public function providers(): JsonResponse
    {
        $connections = AccountingConnection::query()->where('company_uuid', session('company'))->get()->keyBy('provider');

        $providers = array_map(fn (array $provider) => array_merge($provider, [
            'connection' => static::present($connections->get($provider['key'])),
        ]), $this->providers->describe());

        return response()->json(['providers' => $providers]);
    }

    public function appCredentials(Request $request, string $provider): JsonResponse
    {
        return response()->json($this->describeAppCredentials($provider));
    }

    /**
     * Body: `{ values: { client_id: '…', client_secret: '…' } }`. A secret left empty, or sent
     * back as the mask it was shown as, keeps what is stored.
     */
    public function saveAppCredentials(Request $request, string $provider): JsonResponse
    {
        $fields = $this->provider($provider)->credentialFields();
        if ($fields === []) {
            return $this->refuse('This provider takes no app credentials here.');
        }

        $values = $request->input('values');
        if (!is_array($values)) {
            return $this->refuse('Send the credentials as `values`, by field key.');
        }

        AccountingCredentials::saveApp($provider, $values, $fields);

        return response()->json($this->describeAppCredentials($provider));
    }

    public function connect(Request $request, string $provider): JsonResponse
    {
        $redirectTo = $request->input('redirect_to');

        return response()->json([
            'authorize_url' => $this->connections->startAuthorization($provider, session('company'), session('user'), is_string($redirectTo) ? $redirectTo : null),
        ]);
    }

    public function selectTenant(Request $request, string $id): JsonResponse
    {
        $tenantId = $request->input('tenant_id');
        if (!is_scalar($tenantId) || (string) $tenantId === '') {
            return $this->refuse('Choose an organisation.');
        }

        return $this->connectionResponse($this->connections->selectTenant($this->connection($id), (string) $tenantId));
    }

    /**
     * Body: `{ reset?: bool }`. With `reset`, the connection's links, mappings, cached lists and
     * open jobs go too, so a different organisation can be connected.
     */
    public function disconnect(Request $request, string $id): JsonResponse
    {
        return $this->connectionResponse($this->connections->disconnect($this->connection($id), $request->boolean('reset')));
    }

    public function pause(Request $request, string $id): JsonResponse
    {
        return $this->connectionResponse($this->connections->pause($this->connection($id)));
    }

    public function resume(Request $request, string $id): JsonResponse
    {
        return $this->connectionResponse($this->connections->resume($this->connection($id)));
    }

    public function settings(Request $request, string $id): JsonResponse
    {
        return $this->settingsResponse($this->connection($id));
    }

    /**
     * Body: `{ settings: { trigger, start_date, push_payments, pull_payments, update_contacts }, provider_options: { … } }`.
     * Either may be left out. Settings not sent keep their value; `provider_options` is the
     * provider's own form and is stored as sent.
     */
    public function saveSettings(Request $request, string $id): JsonResponse
    {
        $connection = $this->connection($id);

        if ($request->has('settings')) {
            if (!is_array($request->input('settings'))) {
                return $this->refuse('The settings must be an object.');
            }
            $connection->settings = array_merge((array) $connection->settings, $this->validatedSettings($request->input('settings')));
        }

        if ($request->has('provider_options')) {
            $options = $request->input('provider_options');
            if ($options !== null && !is_array($options)) {
                return $this->refuse('The provider options must be an object.');
            }
            $connection->provider_options = $options ?: null;
        }

        $connection->save();

        return $this->settingsResponse($connection);
    }

    /**
     * A connection as the console sees it. Tokens, and what the provider keeps for itself
     * (`provider_state`), are never part of it.
     *
     * @return array<string, mixed>|null
     */
    public static function present(?AccountingConnection $connection): ?array
    {
        if (!$connection) {
            return null;
        }

        return [
            'id'               => $connection->public_id,
            'provider'         => $connection->provider,
            'status'           => $connection->status,
            'external_id'      => $connection->external_id,
            'external_name'    => $connection->external_name,
            'country'          => $connection->country,
            'currency'         => $connection->currency,
            'settings'         => $connection->allSettings(),
            'provider_options' => (object) ($connection->provider_options ?? []),
            'pending_tenants'  => array_values((array) $connection->pending_tenants),
            'connected_by'     => $connection->connected_by_uuid ? User::query()->where('uuid', $connection->connected_by_uuid)->value('name') : null,
            'connected_at'     => $connection->connected_at,
            'last_synced_at'   => $connection->last_synced_at,
            'last_pulled_at'   => $connection->last_pulled_at,
            'paused_until'     => $connection->paused_until,
            'last_error'       => $connection->last_error,
            'last_error_at'    => $connection->last_error_at,
        ];
    }

    protected function connectionResponse(AccountingConnection $connection): JsonResponse
    {
        return response()->json(['connection' => static::present($connection)]);
    }

    protected function settingsResponse(AccountingConnection $connection): JsonResponse
    {
        return response()->json([
            'settings'         => $connection->allSettings(),
            'provider_options' => (object) ($connection->provider_options ?? []),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function describeAppCredentials(string $key): array
    {
        $provider = $this->provider($key);
        $fields   = $provider->credentialFields();

        return [
            'fields' => $fields,
            'values' => (object) AccountingCredentials::masked($key, $fields),
            'source' => AccountingCredentials::source($provider),
        ];
    }

    /**
     * @throws ModelNotFoundException when no provider is installed under the key
     */
    protected function provider(string $key): AccountingProvider
    {
        if (!$this->providers->has($key)) {
            throw new ModelNotFoundException();
        }

        return $this->providers->get($key);
    }

    /**
     * The shared options a request sent, checked. Options it did not send are left out.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException with what is wrong
     */
    protected function validatedSettings(array $input): array
    {
        $settings = [];

        if (array_key_exists('trigger', $input)) {
            if (!in_array($input['trigger'], [AccountingConnection::TRIGGER_ON_SEND, AccountingConnection::TRIGGER_MANUAL], true)) {
                throw new \InvalidArgumentException('Invoices are sent either when they are sent in Ledger (on_send) or only by hand (manual).');
            }
            $settings['trigger'] = $input['trigger'];
        }

        if (array_key_exists('start_date', $input)) {
            $settings['start_date'] = static::date($input['start_date'], 'The start date');
        }

        foreach (['push_payments', 'pull_payments', 'update_contacts'] as $key) {
            if (array_key_exists($key, $input)) {
                $value = filter_var($input[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) {
                    throw new \InvalidArgumentException("[{$key}] must be on or off.");
                }
                $settings[$key] = $value;
            }
        }

        return $settings;
    }

    /**
     * A date a request sent, as `Y-m-d`; null when it sent none.
     *
     * @throws \InvalidArgumentException when it is not a date
     */
    public static function date(mixed $value, string $what): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) (is_scalar($value) ? $value : 'not a date'))->toDateString();
        } catch (\Throwable) {
            throw new \InvalidArgumentException("{$what} must be a date (YYYY-MM-DD).");
        }
    }
}
