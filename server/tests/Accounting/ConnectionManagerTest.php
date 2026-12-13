<?php

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\Jobs\ProcessAccountingSyncJob;
use Fleetbase\Ledger\Accounting\Jobs\RefreshAccountingReference;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Accounting\Services\OAuthStateService;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingOAuthState;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(fn () => World::boot());
afterEach(function () {
    World::tearDown();
    config()->set('oauth.redirect_base', null);
    config()->set('app.url', 'https://api.example.test');
});

/** Start an authorisation and hand back the callback query a provider would send. */
function accountingCallbackQuery(?string $redirectTo = null, ?string $user = 'user-1'): array
{
    $url = World::connections()->startAuthorization('fakebooks', World::COMPANY, $user, $redirectTo);
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    return ['code' => 'abc', 'state' => $query['state']];
}

function accountingErrorCode(callable $callback): ?string
{
    try {
        $callback();
    } catch (AccountingSyncException $e) {
        return $e->error->code;
    }

    return null;
}

test('starting an authorisation issues a one-time state and sends the browser to the provider', function () {
    $url = World::connections()->startAuthorization('fakebooks', World::COMPANY, 'user-1', '/ledger/billing/invoices');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    $state = AccountingOAuthState::query()->first();

    expect($url)->toStartWith('https://fakebooks.test/authorize?state=')
        ->and($query['redirect_uri'])->toBe('https://api.example.test/ledger/accounting/fakebooks/callback')
        ->and($state->token_hash)->toBe(OAuthStateService::hash($query['state']))
        ->and($state->company_uuid)->toBe(World::COMPANY)
        ->and($state->user_uuid)->toBe('user-1')
        ->and($state->redirect_to)->toBe('/ledger/billing/invoices');

    // An address outside the console is never kept.
    World::connections()->startAuthorization('fakebooks', World::COMPANY, null, 'https://elsewhere.test/');
    expect(AccountingOAuthState::query()->orderByDesc('id')->first()->redirect_to)->toBeNull();
});

test('an authorisation cannot start for a provider that is not installed or not set up', function () {
    expect(accountingErrorCode(fn () => World::connections()->startAuthorization('otherbooks', World::COMPANY)))->toBe('unknown_provider');

    World::$provider->configured = false;
    expect(accountingErrorCode(fn () => World::connections()->startAuthorization('fakebooks', World::COMPANY)))->toBe('not_configured')
        ->and(AccountingOAuthState::query()->count())->toBe(0);
});

test('the redirect base is the system setting, then the oauth config, then the app url', function () {
    $connections = World::connections();
    expect($connections->redirectBase())->toBe('https://api.example.test');

    config()->set('oauth.redirect_base', 'https://oauth.example.test/');
    expect($connections->redirectBase())->toBe('https://oauth.example.test');

    World::setting('system.oauth', ['redirect_base' => 'https://public.example.test/']);
    expect($connections->redirectBase())->toBe('https://public.example.test')
        ->and($connections->redirectUri('fakebooks'))->toBe('https://public.example.test/ledger/accounting/fakebooks/callback');

    World::setting('system.oauth', 'not-an-array');
    config()->set('oauth.redirect_base', null);
    config()->set('app.url', null);
    expect($connections->redirectBase())->toBe('');
});

test('only a path inside the console is accepted as somewhere to return to', function () {
    expect(ConnectionManager::consolePath('/ledger/settings/accounting-sync?tab=log'))->toBe('/ledger/settings/accounting-sync?tab=log')
        ->and(ConnectionManager::consolePath(null))->toBeNull()
        ->and(ConnectionManager::consolePath('ledger'))->toBeNull()
        ->and(ConnectionManager::consolePath('//elsewhere.test'))->toBeNull()
        ->and(ConnectionManager::consolePath('/\\elsewhere.test'))->toBeNull()
        ->and(ConnectionManager::consolePath("/a\nb"))->toBeNull();
});

test('an authorisation that reaches one organisation connects it', function () {
    $query      = accountingCallbackQuery('/ledger/billing/invoices');
    $redirectTo = null;
    $connection = World::connections()->completeAuthorization('fakebooks', $query, $redirectTo);
    $credential = AccountingCredentials::tokens(World::COMPANY, 'fakebooks');

    expect($redirectTo)->toBe('/ledger/billing/invoices')
        ->and($connection->status)->toBe(AccountingConnection::STATUS_CONNECTED)
        ->and($connection->external_id)->toBe('org-1')
        ->and($connection->external_name)->toBe('Acme Books')
        ->and($connection->country)->toBe('GB')
        ->and($connection->currency)->toBe('GBP')
        ->and($connection->connected_by_uuid)->toBe('user-1')
        ->and($connection->connected_at)->not->toBeNull()
        ->and($connection->credential_uuid)->toBe($credential->uuid)
        ->and($credential->access_token)->toBe('access-1')
        ->and($credential->refresh_token)->toBe('refresh-1')
        ->and(World::$provider->callsTo('handleCallback')[0]['arguments'])->toBe([$query, 'https://api.example.test/ledger/accounting/fakebooks/callback'])
        ->and(World::$bus->of(RefreshAccountingReference::class)[0]->connectionUuid)->toBe($connection->uuid)
        ->and(AccountingConnection::query()->count())->toBe(1);

    // The state worked once.
    expect(accountingErrorCode(fn () => World::connections()->completeAuthorization('fakebooks', $query)))->toBe('invalid_state');
});

test('a callback without a usable state is refused before the provider is asked anything', function () {
    $redirectTo = 'untouched';

    expect(accountingErrorCode(fn () => World::connections()->completeAuthorization('fakebooks', ['state' => ['x']], $redirectTo)))->toBe('invalid_state')
        ->and(accountingErrorCode(fn () => World::connections()->completeAuthorization('fakebooks', [])))->toBe('invalid_state')
        ->and($redirectTo)->toBe('untouched')
        ->and(World::$provider->callsTo('handleCallback'))->toBe([]);
});

test('a callback the provider rejects leaves no connection, and still says where to return to', function () {
    World::$provider->fail('handleCallback', AccountingSyncException::giveUp('You declined access.', 'access_denied'));
    $redirectTo = null;
    $query      = accountingCallbackQuery('/ledger/billing/invoices');
    expect(accountingErrorCode(function () use ($query, &$redirectTo) { World::connections()->completeAuthorization('fakebooks', $query, $redirectTo); }))->toBe('access_denied')
        ->and($redirectTo)->toBe('/ledger/billing/invoices');

    World::$provider->fail('handleCallback', new RuntimeException('token endpoint said no'));
    try {
        World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery());
    } catch (AccountingSyncException $e) {
        expect($e->error->code)->toBe('callback_failed')
            ->and($e->error->class)->toBe(SyncError::GIVE_UP)
            ->and($e->getMessage())->toBe('token endpoint said no')
            ->and($e->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }

    World::$provider->fail('handleCallback', new RuntimeException(''));
    try {
        World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery());
    } catch (AccountingSyncException $e) {
        expect($e->getMessage())->toBe('Fakebooks did not complete the connection.');
    }

    World::$provider->authorization = new AuthorizationResult(new TokenSet('a'), []);
    expect(accountingErrorCode(fn () => World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery())))->toBe('no_tenants')
        ->and(AccountingConnection::query()->count())->toBe(0)
        ->and(AccountingCredentials::tokens(World::COMPANY, 'fakebooks'))->toBeNull();
});

test('several organisations leave the connection pending until one is chosen', function () {
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a', 'r'), [new Tenant('org-1', 'Acme Books'), new Tenant('org-2', 'Acme Europe', 'DE', 'EUR')]);
    $connection                     = World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery());

    expect($connection->status)->toBe(AccountingConnection::STATUS_PENDING)
        ->and($connection->external_id)->toBeNull()
        ->and(array_column($connection->pending_tenants, 'id'))->toBe(['org-1', 'org-2'])
        ->and($connection->credential_uuid)->not->toBeNull()
        ->and(World::$bus->jobs)->toBe([]);

    expect(accountingErrorCode(fn () => World::connections()->selectTenant($connection, 'org-9')))->toBe('unknown_tenant');

    $connection = World::connections()->selectTenant($connection, 'org-2');
    expect($connection->status)->toBe(AccountingConnection::STATUS_CONNECTED)
        ->and($connection->external_id)->toBe('org-2')
        ->and($connection->external_name)->toBe('Acme Europe')
        ->and($connection->currency)->toBe('EUR')
        ->and($connection->pending_tenants)->toBeNull()
        ->and(World::$bus->of(RefreshAccountingReference::class))->toHaveCount(1)
        ->and(accountingErrorCode(fn () => World::connections()->selectTenant($connection, 'org-1')))->toBe('unknown_tenant');
});

test('reconnecting the same organisation carries on: held jobs go and what is known about it is kept', function () {
    $connection = World::connection(['status' => AccountingConnection::STATUS_NEEDS_RECONNECT, 'country' => 'US', 'last_error' => 'Token revoked', 'last_notified_at' => now(), 'connected_by_uuid' => 'user-0']);
    World::link($connection, AccountingLink::TYPE_INVOICE, 'invoice-1');
    $held    = World::job($connection, ['state' => AccountingSyncJob::STATE_HELD, 'error_class' => SyncError::REAUTHORISE, 'error_message' => 'Token revoked']);
    $blocked = World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED]);

    World::$provider->authorization = new AuthorizationResult(new TokenSet('a-new', 'r-new'), [new Tenant('org-1', 'Acme Books Ltd')]);
    $connection                     = World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery(null, null));

    expect($connection->status)->toBe(AccountingConnection::STATUS_CONNECTED)
        ->and($connection->external_name)->toBe('Acme Books Ltd')
        ->and($connection->country)->toBe('US')
        ->and($connection->currency)->toBe('USD')
        ->and($connection->last_error)->toBeNull()
        ->and($connection->last_notified_at)->toBeNull()
        ->and($connection->connected_by_uuid)->toBe('user-0')
        ->and($held->refresh()->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and($held->error_class)->toBeNull()
        ->and($blocked->refresh()->state)->toBe(AccountingSyncJob::STATE_BLOCKED)
        ->and(World::$bus->of(ProcessAccountingSyncJob::class)[0]->syncJobUuid)->toBe($held->uuid)
        ->and(AccountingCredentials::tokens(World::COMPANY, 'fakebooks')->access_token)->toBe('a-new');
});

test('a connection with linked records refuses a different organisation and stays as it was', function () {
    $connection = World::connection(['status' => AccountingConnection::STATUS_NEEDS_RECONNECT]);
    World::link($connection, AccountingLink::TYPE_INVOICE, 'invoice-1');
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a-other'), [new Tenant('org-2', 'Someone Else')]);

    try {
        World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery());
        $this->fail('The other organisation was accepted.');
    } catch (AccountingSyncException $e) {
        expect($e->error->code)->toBe('different_organisation')
            ->and($e->getMessage())->toBe('This connection is linked to Acme Books. Connect that organisation again, or disconnect and reset to use a different one.');
    }

    $connection->refresh();
    expect($connection->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT)
        ->and($connection->external_id)->toBe('org-1')
        ->and(AccountingCredentials::tokens(World::COMPANY, 'fakebooks')->access_token)->toBe('access-0')
        ->and(World::$bus->jobs)->toBe([]);

    // Several offered, none of them the linked one: refused the same way.
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a-other'), [new Tenant('org-2', 'Someone Else'), new Tenant('org-3', 'Third')]);
    expect(accountingErrorCode(fn () => World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery())))->toBe('different_organisation');

    // Several offered, the linked one among them: that one is connected again without asking.
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a-back'), [new Tenant('org-2', 'Someone Else'), new Tenant('org-1', 'Acme Books')]);
    $connection                     = World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery());
    expect($connection->status)->toBe(AccountingConnection::STATUS_CONNECTED)
        ->and($connection->external_id)->toBe('org-1')
        ->and($connection->pending_tenants)->toBeNull();
});

test('a connection with nothing linked may switch organisation', function () {
    $connection                     = World::connection(['country' => 'US']);
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a-other'), [new Tenant('org-2', 'Someone Else')]);

    $connection = World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery());

    expect($connection->external_id)->toBe('org-2')
        ->and($connection->external_name)->toBe('Someone Else')
        // What was known described the other organisation.
        ->and($connection->country)->toBeNull()
        ->and($connection->currency)->toBeNull()
        ->and(AccountingConnection::query()->count())->toBe(1);
});

test('choosing an organisation other than the linked one is refused, with no name to go on too', function () {
    $connection = World::connection([
        'status'          => AccountingConnection::STATUS_PENDING,
        'external_name'   => null,
        'pending_tenants' => [['id' => 'org-1', 'name' => 'Acme Books'], ['id' => 'org-2', 'name' => 'Someone Else']],
    ]);
    World::link($connection, AccountingLink::TYPE_CUSTOMER, 'customer-1');

    try {
        World::connections()->selectTenant($connection, 'org-2');
        $this->fail('The other organisation was accepted.');
    } catch (AccountingSyncException $e) {
        expect($e->error->code)->toBe('different_organisation')->and($e->getMessage())->toStartWith('This connection is linked to org-1.');
    }

    expect($connection->refresh()->status)->toBe(AccountingConnection::STATUS_PENDING)
        ->and(World::connections()->selectTenant($connection, 'org-1')->status)->toBe(AccountingConnection::STATUS_CONNECTED);
});

test('disconnecting tells the provider, deletes the tokens, cancels open jobs and keeps links and mappings', function () {
    $connection = World::connection(['paused_until' => now()->addHour(), 'last_error' => 'Slow down', 'provider_state' => ['cursor' => 'c-1']]);
    $link       = World::link($connection, AccountingLink::TYPE_INVOICE, 'invoice-1');
    World::mapping($connection, MappingKind::SALES_ACCOUNT, '', 'acc-200');
    $open = World::job($connection);
    $done = World::job($connection, ['state' => AccountingSyncJob::STATE_SUCCEEDED]);

    $connection = World::connections()->disconnect($connection);

    expect($connection->status)->toBe(AccountingConnection::STATUS_DISCONNECTED)
        ->and($connection->credential_uuid)->toBeNull()
        ->and($connection->paused_until)->toBeNull()
        ->and($connection->last_error)->toBeNull()
        ->and($connection->external_id)->toBe('org-1')
        ->and($connection->state('cursor'))->toBe('c-1')
        ->and(World::$provider->callsTo('disconnect'))->toHaveCount(1)
        ->and(World::$provider->callsTo('refresh'))->toBe([])
        ->and(AccountingCredentials::tokens(World::COMPANY, 'fakebooks'))->toBeNull()
        ->and($open->refresh()->state)->toBe(AccountingSyncJob::STATE_CANCELLED)
        ->and($open->finished_at)->not->toBeNull()
        ->and($done->refresh()->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($link->refresh()->external_id)->not->toBeNull()
        ->and($connection->mappings()->count())->toBe(1);
});

test('disconnecting refreshes a stale token first, and goes through even when the provider cannot be told', function () {
    $stale      = new TokenSet('old', 'r-old', now()->subMinute());
    $connection = World::connection([], $stale);
    World::connections()->disconnect($connection);
    expect(array_column(World::$provider->calls, 'method'))->toBe(['refresh', 'disconnect']);

    // The refresh fails: nothing left to revoke, and the connection is not flagged for it.
    World::boot();
    World::$provider->fail('refresh', AccountingSyncException::reauthorise('Token revoked'));
    $connection = World::connections()->disconnect(World::connection([], $stale));
    expect($connection->status)->toBe(AccountingConnection::STATUS_DISCONNECTED)
        ->and(World::$provider->callsTo('disconnect'))->toBe([])
        ->and(World::$notifications->sent)->toBe([])
        ->and(World::logged('warning'))->toBe(['[Accounting sync] The provider could not be told about a disconnect.']);

    // The provider's own disconnect fails.
    World::boot();
    World::$provider->fail('disconnect', new RuntimeException('503'));
    $connection = World::connections()->disconnect(World::connection());
    expect($connection->status)->toBe(AccountingConnection::STATUS_DISCONNECTED)
        ->and(AccountingCredentials::tokens(World::COMPANY, 'fakebooks'))->toBeNull()
        ->and(World::logged('warning'))->toHaveCount(1);

    // No tokens, or a provider that is no longer installed: there is nobody to tell.
    World::boot();
    World::connections()->disconnect(World::connection([], null, false));
    World::connections()->disconnect(World::connection(['provider' => 'otherbooks']));
    expect(World::$provider->calls)->toBe([])
        ->and(AccountingCredentials::tokens(World::COMPANY, 'otherbooks'))->toBeNull();
});

test('disconnecting with reset also deletes links, mappings, lists and open jobs so another organisation can connect', function () {
    $connection = World::connection(['country' => 'US', 'provider_state' => ['cursor' => 'c-1'], 'last_synced_at' => now(), 'last_pulled_at' => now()]);
    $other      = World::connection(['company_uuid' => 'another-company']);
    World::link($connection, AccountingLink::TYPE_INVOICE, 'invoice-1');
    World::link($other, AccountingLink::TYPE_INVOICE, 'invoice-2');
    World::mapping($connection, MappingKind::SALES_ACCOUNT, '', 'acc-200');
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-200');
    World::job($connection);
    World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED]);
    $done = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED]);

    $connection = World::connections()->disconnect($connection, true);

    expect($connection->status)->toBe(AccountingConnection::STATUS_DISCONNECTED)
        ->and($connection->only(['external_id', 'external_name', 'country', 'currency', 'provider_state', 'last_synced_at', 'last_pulled_at']))->toBe([
            'external_id' => null, 'external_name' => null, 'country' => null, 'currency' => null, 'provider_state' => null, 'last_synced_at' => null, 'last_pulled_at' => null,
        ])
        ->and(World::$capsule->table('ledger_accounting_links')->pluck('local_uuid')->all())->toBe(['invoice-2'])
        ->and(World::$capsule->table('ledger_accounting_mappings')->count())->toBe(0)
        ->and(World::$capsule->table('ledger_accounting_reference')->count())->toBe(0)
        ->and(World::$capsule->table('ledger_accounting_sync_jobs')->pluck('uuid')->all())->toBe([$done->uuid]);

    // Now a different organisation is welcome.
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a-other'), [new Tenant('org-2', 'Someone Else')]);
    expect(World::connections()->completeAuthorization('fakebooks', accountingCallbackQuery())->external_id)->toBe('org-2');
});

test('a connection is paused and resumed, and only from the right state', function () {
    $connection = World::connection();

    expect(accountingErrorCode(fn () => World::connections()->resume($connection)))->toBe('not_paused')
        ->and(World::connections()->pause($connection)->status)->toBe(AccountingConnection::STATUS_PAUSED)
        ->and($connection->canSync())->toBeFalse()
        ->and(accountingErrorCode(fn () => World::connections()->pause($connection)))->toBe('not_connected')
        ->and(World::connections()->resume($connection)->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);
});

test('a connection that needs reconnecting holds its jobs and tells its people once a day', function () {
    World::subscribe(AccountingSyncNeedsAttention::class);
    $connection = World::connection();
    $queued     = World::job($connection);
    $waiting    = World::job($connection, ['state' => AccountingSyncJob::STATE_WAITING]);
    $running    = World::job($connection, ['state' => AccountingSyncJob::STATE_RUNNING]);
    $blocked    = World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED]);
    $failed     = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED]);

    World::connections()->markNeedsReconnect($connection, 'The connection was revoked.');

    expect($connection->refresh()->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT)
        ->and($connection->last_error)->toBe('The connection was revoked.')
        ->and($connection->last_error_at)->not->toBeNull()
        ->and($connection->last_notified_at)->not->toBeNull()
        ->and([$queued->refresh()->state, $waiting->refresh()->state, $running->refresh()->state])->toBe(['held', 'held', 'held'])
        ->and([$blocked->refresh()->state, $failed->refresh()->state])->toBe(['blocked', 'failed'])
        ->and(World::$notifications->sent)->toHaveCount(1);

    $notification = World::$notifications->sent[0][1];
    $mail         = $notification->toMail(null);
    expect($notification)->toBeInstanceOf(AccountingSyncNeedsAttention::class)
        ->and($notification->via(null))->toBe(['mail', 'database'])
        ->and($mail)->toBeInstanceOf(MailMessage::class)
        ->and($mail->subject)->toBe('Fakebooks needs reconnecting')
        ->and($mail->introLines[0])->toContain('The connection was revoked.')
        ->and($mail->actionUrl)->toEndWith(ConnectionManager::DEFAULT_REDIRECT)
        ->and($notification->toArray(null))->toMatchArray([
            'event'         => 'accounting_sync.needs_attention',
            'connection_id' => $connection->public_id,
            'provider'      => 'fakebooks',
            'reason'        => AccountingSyncNeedsAttention::REASON_RECONNECT,
        ]);

    // Again the same day: nothing more is sent, whatever the reason.
    World::connections()->markNeedsReconnect($connection, 'Still revoked.');
    expect(World::connections()->notify($connection, AccountingSyncNeedsAttention::REASON_FAILING, 'An invoice failed.'))->toBeFalse()
        ->and(World::$notifications->sent)->toHaveCount(1);

    Carbon::setTestNow(now()->addDay()->addMinute());
    expect(World::connections()->notify($connection, AccountingSyncNeedsAttention::REASON_FAILING, 'An invoice failed.'))->toBeTrue()
        ->and(World::$notifications->sent)->toHaveCount(2);

    $failing = World::$notifications->sent[1][1];
    expect($failing->toMail(null)->subject)->toBe('Records are failing to sync to Fakebooks')
        ->and($failing->toArray(null)['reason'])->toBe(AccountingSyncNeedsAttention::REASON_FAILING)
        ->and($failing->toArray(null)['message'])->toContain('An invoice failed.');
});

test('a notification that cannot be sent is logged and does not stop the sync', function () {
    World::subscribe(AccountingSyncNeedsAttention::class);
    World::$notifications->throw = true;
    $connection                  = World::connection(['provider' => 'otherbooks']);

    expect(World::connections()->notify($connection, AccountingSyncNeedsAttention::REASON_FAILING, 'An invoice failed.'))->toBeTrue()
        ->and(World::logged('warning'))->toBe(['[Accounting sync] A notification could not be sent.'])
        ->and($connection->refresh()->last_notified_at)->not->toBeNull();

    // With no context the notification still reads properly, naming the provider by its key.
    $bare = new AccountingSyncNeedsAttention($connection);
    expect($bare->toMail(null)->subject)->toBe('Records are failing to sync to otherbooks')
        ->and($bare->toArray(null)['message'])->toBeString()->not->toBe('');
});

test('a credential is handed back as it is while fresh and refreshed when it is about to run out', function () {
    $connection = World::connection();
    expect(World::connections()->freshCredential($connection)->access_token)->toBe('access-0')
        ->and(World::$provider->callsTo('refresh'))->toBe([]);

    $connection = World::connection(['company_uuid' => 'company-2'], new TokenSet('old', 'r-old', now()->addSeconds(30), null, ['read']));
    $fresh      = World::connections()->freshCredential($connection);

    expect($fresh->access_token)->toBe('access-2')
        ->and($fresh->refresh_token)->toBe('refresh-2')
        ->and($fresh->scopes)->toBe(['read'])
        ->and($connection->credential->access_token)->toBe('access-2')
        ->and(AccountingCredentials::tokens('company-2', 'fakebooks')->access_token)->toBe('access-2')
        ->and(World::$provider->callsTo('refresh'))->toHaveCount(1);

    // Forced, though nothing is about to run out.
    World::$provider->refreshed = new TokenSet('access-3');
    expect(World::connections()->refreshCredential($connection)->access_token)->toBe('access-3')
        ->and(AccountingCredentials::tokens('company-2', 'fakebooks')->refresh_token)->toBe('refresh-2');
});

test('a connection without tokens has to be connected again', function () {
    $connection = World::connection([], null, false);

    foreach (['freshCredential', 'refreshCredential'] as $method) {
        try {
            World::connections()->{$method}($connection);
            $this->fail('No tokens, yet a credential came back.');
        } catch (AccountingSyncException $e) {
            expect($e->error->class)->toBe(SyncError::REAUTHORISE)->and($e->error->code)->toBe('no_tokens');
        }
    }
});

test('a refresh the provider refuses marks the connection; one that merely failed does not', function () {
    $connection = World::connection([], new TokenSet('old', 'r-old', now()->subMinute()));
    World::$provider->fail('refresh', new RuntimeException('gateway timeout'));

    try {
        World::connections()->freshCredential($connection);
        $this->fail('The refresh went through.');
    } catch (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::RETRY)
            ->and($e->getMessage())->toBe('gateway timeout')
            ->and($e->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }
    expect($connection->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);

    World::$provider->fail('refresh', AccountingSyncException::reauthorise('The refresh token has expired.', 'invalid_grant'));
    expect(accountingErrorCode(fn () => World::connections()->freshCredential($connection)))->toBe('invalid_grant')
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT)
        ->and($connection->last_error)->toBe('The refresh token has expired.')
        ->and(AccountingCredentials::tokens(World::COMPANY, 'fakebooks')->access_token)->toBe('old');
});

test('two workers never spend the same refresh token', function () {
    $connection = World::connection([], new TokenSet('old', 'r-old', now()->subMinute()));
    $credential = $connection->credential;

    // Someone else refreshed while this worker waited: their tokens are used, the provider is not asked again.
    Carbon::setTestNow(now()->addSeconds(5));
    World::$capsule->table('ledger_accounting_credentials')->where('uuid', $credential->uuid)->update(['refreshed_at' => now(), 'expires_at' => now()->addHour()]);
    Carbon::setTestNow();
    expect(World::connections()->freshCredential($connection)->expires_at->isFuture())->toBeTrue()
        ->and(World::$provider->callsTo('refresh'))->toBe([]);

    // Someone else holds the lock and does not finish in time: try again later.
    $manager = new class(World::$registry, World::states(), World::queue()) extends ConnectionManager {
        protected int $refreshWaitSeconds = 0;
    };
    Cache::lock('ledger:accounting:refresh:' . $credential->uuid, 30)->get();
    try {
        $manager->refreshCredential($connection);
        $this->fail('The refresh went through while another held the lock.');
    } catch (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::RETRY)->and($e->error->code)->toBe('refresh_busy');
    }
    expect(World::$provider->callsTo('refresh'))->toBe([])
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);
});

test('a failure is classified by whoever threw it, and by the provider otherwise', function () {
    $connection = World::connection();
    $own        = AccountingSyncException::fixRecord('The invoice has no lines.', 'no_lines');

    expect(World::connections()->classify($connection, $own))->toBe($own->error)
        ->and(World::connections()->classify($connection, new RuntimeException('timeout'))->class)->toBe(SyncError::RETRY);

    World::$provider->classifier = fn (Throwable $e) => new SyncError(SyncError::FIX_RECORD, 'Classified: ' . $e->getMessage(), 'validation', providerStatus: 400);
    expect(World::connections()->classify($connection, new RuntimeException('bad date'))->message)->toBe('Classified: bad date');

    // A classifier that itself breaks, or a provider that is gone, must not lose the failure.
    World::$provider->classifier = fn () => throw new LogicException('classifier bug');
    $unknown                     = World::connection(['company_uuid' => 'company-2', 'provider' => 'otherbooks']);
    expect(World::connections()->classify($connection, new RuntimeException('timeout'))->message)->toBe('timeout')
        ->and(World::connections()->classify($unknown, new RuntimeException(''))->message)->toBe('RuntimeException')
        ->and(World::connections()->classify($unknown, new RuntimeException(''))->class)->toBe(SyncError::RETRY);
});

test('a wait keeps the whole connection back until the provider said, or a quarter of an hour', function () {
    $connection = World::connection();
    $until      = now()->addMinutes(3)->startOfSecond();

    World::connections()->failed($connection, new AccountingSyncException(new SyncError(SyncError::WAIT, 'Rate limit reached.', 'rate_limited', $until)));
    expect($connection->refresh()->paused_until->equalTo($until))->toBeTrue()
        ->and($connection->last_error)->toBe('Rate limit reached.')
        ->and($connection->status)->toBe(AccountingConnection::STATUS_CONNECTED)
        ->and($connection->canSync())->toBeFalse();

    foreach ([null, now()->subMinute()] as $retryAt) {
        World::connections()->failed($connection, new AccountingSyncException(new SyncError(SyncError::WAIT, 'Rate limit reached.', 'rate_limited', $retryAt)));
        expect((int) round(now()->diffInMinutes($connection->refresh()->paused_until)))->toBe(ConnectionManager::DEFAULT_WAIT_MINUTES);
    }

    // Other classes leave the connection alone.
    $other = World::connection(['company_uuid' => 'company-2']);
    expect(World::connections()->failed($other, new RuntimeException('timeout'))->class)->toBe(SyncError::RETRY)
        ->and($other->refresh()->paused_until)->toBeNull()
        ->and($other->last_error)->toBeNull();
});
