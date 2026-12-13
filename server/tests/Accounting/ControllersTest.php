<?php

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\AccountingSyncController;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\AccountingSyncJobController;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\AccountingSyncMappingController;
use Fleetbase\Ledger\Http\Controllers\Public\AccountingCallbackController;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingOAuthState;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

beforeEach(function () {
    World::boot();
    World::actAs('admin');
});
afterEach(fn () => World::tearDown());

/**
 * Call a controller action the way the router does (through `callAction`, where the permission
 * check lives) and hand back [status, body].
 */
function accountingCall(string $controller, string $action, array $input = [], array $route = [], string $method = 'POST'): array
{
    $request  = World::request($input, $method);
    $response = Container::getInstance()->make($controller)->callAction($action, $action === 'providers' ? [] : [$request, ...$route]);

    return [$response->getStatusCode(), World::json($response)];
}

function accountingSync(string $action, array $input = [], array $route = [], string $method = 'POST'): array
{
    return accountingCall(AccountingSyncController::class, $action, $input, $route, $method);
}

function accountingMapping(string $action, array $input = [], array $route = [], string $method = 'POST'): array
{
    return accountingCall(AccountingSyncMappingController::class, $action, $input, $route, $method);
}

function accountingJobs(string $action, array $input = [], array $route = [], string $method = 'POST'): array
{
    return accountingCall(AccountingSyncJobController::class, $action, $input, $route, $method);
}

/** Where the callback sends the browser, as [path, query]. */
function accountingCallback(array $query, string $provider = 'fakebooks', ?ConnectionManager $connections = null): array
{
    $response = (new AccountingCallbackController($connections ?? World::connections()))->handle(Request::create('/ledger/accounting/' . $provider . '/callback', 'GET', $query), $provider);
    $url      = $response->getTargetUrl();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

    return [$response->getStatusCode(), parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST) . parse_url($url, PHP_URL_PATH), $params];
}

// -- Who may call what ----------------------------------------------------------------------

test('reading needs the view permission and changing needs manage', function () {
    $connection = World::connection();
    $reads      = [
        [AccountingSyncController::class, 'providers', []],
        [AccountingSyncController::class, 'settings', [$connection->public_id]],
        [AccountingSyncMappingController::class, 'mappings', [$connection->public_id]],
        [AccountingSyncMappingController::class, 'reference', [$connection->public_id]],
        [AccountingSyncJobController::class, 'jobs', [$connection->public_id]],
        [AccountingSyncJobController::class, 'backfillCount', [$connection->public_id]],
        [AccountingSyncJobController::class, 'links', []],
    ];
    $changes = [
        [AccountingSyncController::class, 'connect', ['fakebooks']],
        [AccountingSyncController::class, 'pause', [$connection->public_id]],
        [AccountingSyncController::class, 'disconnect', [$connection->public_id]],
        [AccountingSyncController::class, 'saveSettings', [$connection->public_id]],
        [AccountingSyncMappingController::class, 'saveMappings', [$connection->public_id]],
        [AccountingSyncMappingController::class, 'refreshReference', [$connection->public_id]],
        [AccountingSyncJobController::class, 'retryFailed', [$connection->public_id]],
        [AccountingSyncJobController::class, 'backfill', [$connection->public_id]],
        [AccountingSyncJobController::class, 'sync', []],
        [AccountingSyncJobController::class, 'resolveLink', ['some-link']],
    ];
    $statuses = fn (array $calls) => array_map(fn (array $call) => accountingCall($call[0], $call[1], ['since' => '2026-01-01'], $call[2], 'GET')[0], $calls);

    // Nobody signed in.
    World::actAs(null);
    expect(array_unique($statuses($reads)))->toBe([403])
        ->and(array_unique($statuses($changes)))->toBe([403])
        ->and(accountingSync('providers')[1])->toBe(['error' => 'You are not allowed to view accounting sync.'])
        ->and(accountingSync('pause', [], [$connection->public_id])[1])->toBe(['error' => 'You are not allowed to manage accounting sync.']);

    // A company user with nothing granted.
    World::actAs('user');
    expect(array_unique($statuses($reads)))->toBe([403])
        ->and(array_unique($statuses($changes)))->toBe([403]);

    // Read-only.
    World::actAs('user', ['ledger view accounting-sync']);
    expect(array_unique($statuses($reads)))->toBe([200])
        ->and(array_unique($statuses($changes)))->toBe([403])
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);

    // Manage alone changes things; reading is its own permission.
    World::actAs('user', ['ledger manage accounting-sync']);
    expect(accountingSync('pause', [], [$connection->public_id])[0])->toBe(200)
        ->and(accountingSync('settings', [], [$connection->public_id], 'GET')[0])->toBe(403);
});

test('the instance app credentials are for an administrator of the instance only', function () {
    World::actAs('user', ['ledger view accounting-sync', 'ledger manage accounting-sync']);
    expect(accountingSync('appCredentials', [], ['fakebooks'], 'GET'))->toBe([403, ['error' => 'Only an administrator of this instance can do that.']])
        ->and(accountingSync('saveAppCredentials', ['values' => ['client_id' => 'x']], ['fakebooks'], 'PUT')[0])->toBe(403)
        ->and(AccountingCredentials::app('fakebooks'))->toBeNull();

    World::actAs(null);
    expect(accountingSync('appCredentials', [], ['fakebooks'], 'GET')[0])->toBe(403);

    World::actAs('admin');
    expect(accountingSync('appCredentials', [], ['fakebooks'], 'GET'))->toBe([200, [
        'fields' => World::$provider->fields,
        'values' => ['client_id' => null, 'client_secret' => null],
        'source' => 'env',
    ]]);
});

// -- Providers and app credentials ----------------------------------------------------------

test('the providers list describes each provider and the company connection to it', function () {
    [$status, $body] = accountingSync('providers');
    expect($status)->toBe(200)
        ->and($body['providers'])->toHaveCount(1)
        ->and($body['providers'][0]['key'])->toBe('fakebooks')
        ->and($body['providers'][0]['label'])->toBe('Fakebooks')
        ->and($body['providers'][0]['configured'])->toBeTrue()
        ->and($body['providers'][0]['capabilities']['push_invoices'])->toBeTrue()
        ->and($body['providers'][0]['credential_fields'])->toBe(World::$provider->fields)
        ->and($body['providers'][0]['connection'])->toBeNull();

    Carbon::setTestNow('2026-06-15 12:00:00');
    $user       = World::actAs('admin');
    $connection = World::connection([
        'country'        => 'GB', 'connected_by_uuid' => $user->uuid, 'settings' => ['trigger' => 'manual'], 'provider_options' => ['invoice_status' => 'DRAFT'],
        'provider_state' => ['cursor' => 'secret-cursor'], 'last_error' => 'Slow down', 'last_error_at' => now(), 'last_notified_at' => now(),
    ]);
    World::connection(['company_uuid' => 'company-2', 'external_name' => 'Someone Else']);

    [, $body] = accountingSync('providers');
    $json     = json_encode($body);
    expect($body['providers'][0]['connection'])->toBe([
        'id'               => $connection->public_id,
        'provider'         => 'fakebooks',
        'status'           => 'connected',
        'external_id'      => 'org-1',
        'external_name'    => 'Acme Books',
        'country'          => 'GB',
        'currency'         => 'USD',
        'settings'         => ['trigger' => 'manual', 'start_date' => null, 'push_payments' => true, 'pull_payments' => true, 'update_contacts' => false],
        'provider_options' => ['invoice_status' => 'DRAFT'],
        'pending_tenants'  => [],
        'connected_by'     => 'Pat Example',
        'connected_at'     => '2026-06-14T12:00:00.000000Z',
        'last_synced_at'   => null,
        'last_pulled_at'   => null,
        'paused_until'     => null,
        'last_error'       => 'Slow down',
        'last_error_at'    => '2026-06-15T12:00:00.000000Z',
    ])
        // Tokens, and what the provider keeps for itself, never leave the server.
        ->and($json)->not->toContain('access-0')
        ->and($json)->not->toContain('refresh-0')
        ->and($json)->not->toContain('secret-cursor')
        ->and($json)->not->toContain('credential_uuid')
        ->and($json)->not->toContain('provider_state');
});

test('an administrator saves app credentials and only ever sees secrets masked', function () {
    [$status, $body] = accountingSync('saveAppCredentials', ['values' => ['client_id' => 'abc', 'client_secret' => 'shh']], ['fakebooks'], 'PUT');
    expect($status)->toBe(200)
        ->and($body['values'])->toBe(['client_id' => 'abc', 'client_secret' => AccountingCredentials::MASK])
        ->and($body['source'])->toBe('saved')
        ->and(json_encode($body))->not->toContain('shh')
        ->and(AccountingCredentials::app('fakebooks'))->toBe(['client_id' => 'abc', 'client_secret' => 'shh']);

    // The mask sent back keeps the secret.
    accountingSync('saveAppCredentials', ['values' => ['client_id' => 'def', 'client_secret' => AccountingCredentials::MASK]], ['fakebooks'], 'PUT');
    expect(AccountingCredentials::app('fakebooks'))->toBe(['client_id' => 'def', 'client_secret' => 'shh'])
        ->and(accountingSync('saveAppCredentials', ['values' => 'abc'], ['fakebooks'], 'PUT'))->toBe([422, ['error' => 'Send the credentials as `values`, by field key.']])
        ->and(accountingSync('appCredentials', [], ['otherbooks'], 'GET'))->toBe([404, ['error' => 'Not found.']])
        ->and(accountingSync('saveAppCredentials', ['values' => []], ['otherbooks'], 'PUT')[0])->toBe(404);

    World::$provider->fields = [];
    expect(accountingSync('saveAppCredentials', ['values' => ['x' => 'y']], ['fakebooks'], 'PUT'))->toBe([422, ['error' => 'This provider takes no app credentials here.']]);
});

// -- The connection -------------------------------------------------------------------------

test('connect hands back where to send the browser, for the session company and user', function () {
    $user            = World::actAs('admin');
    [$status, $body] = accountingSync('connect', ['redirect_to' => '/ledger/billing/invoices'], ['fakebooks']);
    $state           = AccountingOAuthState::query()->first();

    expect($status)->toBe(200)
        ->and($body['authorize_url'])->toStartWith('https://fakebooks.test/authorize?state=')
        ->and($state->only(['company_uuid', 'user_uuid', 'redirect_to']))->toBe(['company_uuid' => World::COMPANY, 'user_uuid' => $user->uuid, 'redirect_to' => '/ledger/billing/invoices']);

    accountingSync('connect', ['redirect_to' => ['not', 'a', 'path']], ['fakebooks']);
    expect(AccountingOAuthState::query()->orderByDesc('id')->first()->redirect_to)->toBeNull()
        ->and(accountingSync('connect', [], ['otherbooks']))->toBe([422, ['error' => 'No accounting provider is installed as [otherbooks].']]);

    World::$provider->configured = false;
    expect(accountingSync('connect', [], ['fakebooks'])[0])->toBe(422);
});

test('a pending connection is completed by choosing its organisation', function () {
    $connection = World::connection(['status' => AccountingConnection::STATUS_PENDING, 'external_id' => null, 'external_name' => null, 'pending_tenants' => [['id' => 'org-1', 'name' => 'Acme Books'], ['id' => 'org-2', 'name' => 'Acme Europe', 'currency' => 'EUR']]]);

    expect(accountingSync('selectTenant', [], [$connection->public_id]))->toBe([422, ['error' => 'Choose an organisation.']])
        ->and(accountingSync('selectTenant', ['tenant_id' => ['org-2']], [$connection->public_id])[0])->toBe(422)
        ->and(accountingSync('selectTenant', ['tenant_id' => 'org-9'], [$connection->public_id])[0])->toBe(422);

    [$status, $body] = accountingSync('selectTenant', ['tenant_id' => 'org-2'], [$connection->uuid]);
    expect($status)->toBe(200)
        ->and($body['connection']['status'])->toBe('connected')
        ->and($body['connection']['external_name'])->toBe('Acme Europe')
        ->and($body['connection']['currency'])->toBe('EUR')
        ->and($body['connection']['pending_tenants'])->toBe([]);
});

test('a connection is found by its public id or uuid, and only within the session company', function () {
    $other = World::connection(['company_uuid' => 'company-2']);

    expect(accountingSync('pause', [], [$other->public_id]))->toBe([404, ['error' => 'Not found.']])
        ->and(accountingSync('settings', [], [$other->uuid], 'GET')[0])->toBe(404)
        ->and(accountingSync('settings', [], ['accounting_nope'], 'GET')[0])->toBe(404)
        ->and($other->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);
});

test('a connection is paused, resumed and disconnected', function () {
    $connection = World::connection();
    World::link($connection, AccountingLink::TYPE_INVOICE, 'invoice-1');

    expect(accountingSync('resume', [], [$connection->public_id]))->toBe([422, ['error' => 'Only a paused connection can be resumed.']])
        ->and(accountingSync('pause', [], [$connection->public_id])[1]['connection']['status'])->toBe('paused')
        ->and(accountingSync('resume', [], [$connection->public_id])[1]['connection']['status'])->toBe('connected');

    [$status, $body] = accountingSync('disconnect', [], [$connection->public_id]);
    expect($status)->toBe(200)
        ->and($body['connection']['status'])->toBe('disconnected')
        ->and($body['connection']['external_id'])->toBe('org-1')
        ->and(AccountingLink::query()->count())->toBe(1);

    // With reset the organisation is let go, links and all.
    [, $body] = accountingSync('disconnect', ['reset' => true], [$connection->public_id]);
    expect($body['connection']['external_id'])->toBeNull()
        ->and(AccountingLink::query()->count())->toBe(0);
});

test('settings are read with their defaults and saved a field at a time', function () {
    $connection = World::connection();

    expect(accountingSync('settings', [], [$connection->public_id], 'GET'))->toBe([200, [
        'settings'         => ['trigger' => 'on_send', 'start_date' => null, 'push_payments' => true, 'pull_payments' => true, 'update_contacts' => false],
        'provider_options' => [],
    ]]);

    [$status, $body] = accountingSync('saveSettings', [
        'settings'         => ['trigger' => 'manual', 'start_date' => '2026-02-01T00:00:00Z', 'push_payments' => 'false', 'update_contacts' => 1, 'unknown' => 'dropped'],
        'provider_options' => ['invoice_status' => 'AUTHORISED', 'branding_theme' => 'theme-1'],
    ], [$connection->public_id], 'PUT');
    expect($status)->toBe(200)
        ->and($body)->toBe([
            'settings'         => ['trigger' => 'manual', 'start_date' => '2026-02-01', 'push_payments' => false, 'pull_payments' => true, 'update_contacts' => true],
            'provider_options' => ['invoice_status' => 'AUTHORISED', 'branding_theme' => 'theme-1'],
        ])
        ->and($connection->refresh()->settings)->not->toHaveKey('unknown');

    // One field: the rest keep their value. The start date can be cleared.
    [, $body] = accountingSync('saveSettings', ['settings' => ['pull_payments' => false, 'start_date' => '']], [$connection->public_id], 'PUT');
    expect($body['settings'])->toBe(['trigger' => 'manual', 'start_date' => null, 'push_payments' => false, 'pull_payments' => false, 'update_contacts' => true])
        ->and($body['provider_options'])->toBe(['invoice_status' => 'AUTHORISED', 'branding_theme' => 'theme-1']);

    [, $body] = accountingSync('saveSettings', ['provider_options' => null], [$connection->public_id], 'PUT');
    expect($body['provider_options'])->toBe([])
        ->and($body['settings']['trigger'])->toBe('manual');
});

test('settings that make no sense are refused and nothing is saved', function (array $input, string $error) {
    $connection = World::connection();

    expect(accountingSync('saveSettings', $input, [$connection->public_id], 'PUT'))->toBe([422, ['error' => $error]])
        ->and($connection->refresh()->settings)->toBeNull()
        ->and($connection->provider_options)->toBeNull();
})->with([
    'a trigger Ledger does not have' => [['settings' => ['trigger' => 'hourly']], 'Invoices are sent either when they are sent in Ledger (on_send) or only by hand (manual).'],
    'a start date that is no date'   => [['settings' => ['start_date' => 'the beginning']], 'The start date must be a date (YYYY-MM-DD).'],
    'a start date that is a list'    => [['settings' => ['start_date' => ['2026']]], 'The start date must be a date (YYYY-MM-DD).'],
    'a switch that is neither'       => [['settings' => ['push_payments' => 'sometimes']], '[push_payments] must be on or off.'],
    'settings that are not a set'    => [['settings' => 'manual'], 'The settings must be an object.'],
    'options that are not a set'     => [['provider_options' => 'DRAFT'], 'The provider options must be an object.'],
]);

// -- Mapping and lists ----------------------------------------------------------------------

test('the mapping screen gets what is chosen, what could be chosen and what is still missing', function () {
    $connection = World::connection();
    World::invoice([], [['description' => 'A', 'amount' => 100, 'tax_rate' => 20]]);
    World::mapping($connection, MappingKind::SALES_ACCOUNT, '', 'acc-200', ['external_code' => '200', 'label' => 'Sales']);

    [$status, $body] = accountingMapping('mappings', [], [$connection->public_id], 'GET');

    expect($status)->toBe(200)
        ->and($body['mappings'])->toBe([['kind' => 'sales_account', 'local_key' => '', 'external_id' => 'acc-200', 'external_code' => '200', 'label' => 'Sales']])
        ->and($body['needed']['sales_account'])->toBeTrue()
        ->and($body['needed']['payment_methods'][0])->toBe(['key' => 'bank_transfer', 'label' => 'Bank Transfer'])
        ->and($body['needed']['tax_rates'])->toBe(['20'])
        ->and(array_column($body['missing'], 'kind'))->not->toContain('sales_account')
        ->and(end($body['missing']))->toBe(['kind' => 'tax_rate', 'local_key' => '20', 'message' => 'Map tax 20%']);
});

test('saving mappings answers with the screen as it now stands, or with what is wrong', function () {
    $connection = World::connection();
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-200', ['code' => '200', 'name' => 'Sales']);

    [$status, $body] = accountingMapping('saveMappings', ['mappings' => [
        ['kind' => 'sales_account', 'local_key' => '', 'external_id' => 'acc-200'],
        ['kind' => 'payment_account', 'local_key' => '', 'external_id' => 'acc-200', 'label' => 'Till'],
    ]], [$connection->public_id], 'PUT');
    expect($status)->toBe(200)
        ->and($body['mappings'])->toBe([
            ['kind' => 'payment_account', 'local_key' => '', 'external_id' => 'acc-200', 'external_code' => '200', 'label' => 'Till'],
            ['kind' => 'sales_account', 'local_key' => '', 'external_id' => 'acc-200', 'external_code' => '200', 'label' => 'Sales'],
        ])
        ->and($body['missing'])->toBe([]);

    expect(accountingMapping('saveMappings', ['mappings' => 'sales'], [$connection->public_id], 'PUT'))->toBe([422, ['error' => 'Send the mappings as a list.']])
        ->and(accountingMapping('saveMappings', ['mappings' => [['kind' => 'sales_account', 'external_id' => 'acc-999']]], [$connection->public_id], 'PUT'))
        ->toBe([422, ['error' => 'acc-999 is not in the list from the provider. Refresh the list and choose again.']]);
});

test('the provider lists are read from the cache and fetched again on request', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection();

    expect(accountingMapping('reference', [], [$connection->public_id], 'GET'))->toBe([200, ['reference' => [], 'fetched_at' => null]]);

    World::$provider->reference = [
        ReferenceKind::ACCOUNT  => [new ReferenceItem('acc-200', 'Sales', '200', 'REVENUE', true, ['tax_type' => 'OUTPUT'])],
        ReferenceKind::TAX_RATE => [new ReferenceItem('tax-out', '20% VAT', 'OUTPUT2')],
    ];
    [$status, $body] = accountingMapping('refreshReference', [], [$connection->public_id]);
    expect($status)->toBe(200)
        ->and($body['reference'])->toBe([
            ['kind' => 'account', 'external_id' => 'acc-200', 'code' => '200', 'name' => 'Sales', 'type' => 'REVENUE', 'active' => true, 'data' => ['tax_type' => 'OUTPUT']],
            ['kind' => 'tax_rate', 'external_id' => 'tax-out', 'code' => 'OUTPUT2', 'name' => '20% VAT', 'type' => null, 'active' => true, 'data' => []],
        ])
        ->and($body['fetched_at'])->toBe('2026-06-15T12:00:00.000000Z')
        ->and(World::$provider->callsTo('fetchReferenceData'))->toHaveCount(4);

    // One kind only.
    [, $body] = accountingMapping('refreshReference', ['kind' => 'tax_rate'], [$connection->public_id]);
    expect(array_column($body['reference'], 'kind'))->toBe(['tax_rate'])
        ->and(World::$provider->callsTo('fetchReferenceData'))->toHaveCount(5)
        ->and(array_column(accountingMapping('reference', ['kind' => 'account'], [$connection->public_id], 'GET')[1]['reference'], 'external_id'))->toBe(['acc-200'])
        ->and(accountingMapping('reference', ['kind' => ['account']], [$connection->public_id], 'GET')[1]['reference'])->toHaveCount(2);

    expect(accountingMapping('refreshReference', ['kind' => 'journals'], [$connection->public_id]))->toBe([422, ['error' => '[journals] is not a list Ledger keeps.']]);
    World::$provider->fail('fetchReferenceData', new RuntimeException('502 from the provider'));
    expect(accountingMapping('refreshReference', [], [$connection->public_id]))->toBe([422, ['error' => '502 from the provider']]);
});

// -- The log --------------------------------------------------------------------------------

test('the log lists the queue newest first, filtered and counted, each row with its record', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection();
    $invoice    = World::invoice();
    $payment    = World::payment($invoice);
    $stray      = World::payment($invoice, ['subject_uuid' => null]);

    $failed  = World::job($connection, ['local_uuid' => $invoice->uuid, 'state' => 'failed', 'attempts' => 8, 'error_class' => 'fix_record', 'error_code' => 'validation', 'error_message' => 'Bad date', 'updated_at' => '2026-06-15 11:00:00', 'created_at' => '2026-06-10 09:00:00']);
    $paid    = World::job($connection, ['action' => 'push_payment', 'local_type' => 'payment', 'local_uuid' => $payment->uuid, 'state' => 'succeeded', 'updated_at' => '2026-06-15 10:00:00', 'created_at' => '2026-06-12 09:00:00']);
    $contact = World::job($connection, ['action' => 'push_contact', 'local_type' => 'customer', 'local_uuid' => $invoice->customer_uuid, 'state' => 'blocked', 'updated_at' => '2026-06-15 09:00:00', 'created_at' => '2026-06-13 09:00:00']);
    $pull    = World::job($connection, ['action' => 'pull_payments', 'local_type' => null, 'local_uuid' => null, 'state' => 'queued', 'triggered_by' => 'schedule', 'updated_at' => '2026-06-15 08:00:00', 'created_at' => '2026-06-14 09:00:00']);
    World::job($connection, ['action' => 'push_payment', 'local_type' => 'payment', 'local_uuid' => $stray->uuid, 'state' => 'waiting', 'updated_at' => '2026-06-15 07:00:00', 'created_at' => '2026-06-14 10:00:00']);
    World::job($connection, ['local_uuid' => 'deleted-invoice', 'state' => 'running', 'updated_at' => '2026-06-15 06:00:00', 'created_at' => '2026-06-14 11:00:00']);
    World::job($connection, ['local_uuid' => 'held-invoice', 'state' => 'held', 'updated_at' => '2026-06-15 05:00:00', 'created_at' => '2026-06-14 12:00:00']);
    World::job(World::connection(['company_uuid' => 'company-2']), ['state' => 'failed']);

    [$status, $body] = accountingJobs('jobs', [], [$connection->public_id], 'GET');
    expect($status)->toBe(200)
        ->and($body['meta'])->toBe(['total' => 7, 'page' => 1, 'limit' => 25])
        ->and($body['counts'])->toBe(['failed' => 1, 'blocked' => 1, 'held' => 1, 'queued' => 3])
        ->and(array_column($body['jobs'], 'id'))->toHaveCount(7)
        ->and($body['jobs'][0])->toBe([
            'id'              => $failed->public_id,
            'action'          => 'push_invoice',
            'local_type'      => 'invoice',
            'local_uuid'      => $invoice->uuid,
            'state'           => 'failed',
            'attempts'        => 8,
            'next_attempt_at' => '2026-06-15T12:00:00.000000Z',
            'error_class'     => 'fix_record',
            'error_code'      => 'validation',
            'error_message'   => 'Bad date',
            'triggered_by'    => 'event',
            'started_at'      => null,
            'finished_at'     => null,
            'created_at'      => '2026-06-10T09:00:00.000000Z',
            'updated_at'      => '2026-06-15T11:00:00.000000Z',
            'record'          => ['type' => 'invoice', 'id' => $invoice->public_id, 'label' => $invoice->number],
        ])
        ->and(array_column($body['jobs'], 'record'))->toBe([
            ['type' => 'invoice', 'id' => $invoice->public_id, 'label' => $invoice->number],
            ['type' => 'payment', 'id' => $payment->public_id, 'label' => "Payment on {$invoice->number}"],
            ['type' => 'customer', 'id' => $invoice->customer_uuid, 'label' => 'Customer'],
            null,
            ['type' => 'payment', 'id' => $stray->public_id, 'label' => 'Payment'],
            ['type' => 'invoice', 'id' => null, 'label' => null],
            ['type' => 'invoice', 'id' => null, 'label' => null],
        ]);

    $ids = fn (array $filters) => array_column(accountingJobs('jobs', $filters, [$connection->public_id], 'GET')[1]['jobs'], 'id');
    expect($ids(['state' => 'failed']))->toBe([$failed->public_id])
        ->and($ids(['state' => ['failed', 'blocked']]))->toBe([$failed->public_id, $contact->public_id])
        ->and($ids(['local_type' => 'payment']))->toHaveCount(2)
        ->and($ids(['from' => '2026-06-12', 'to' => '2026-06-13']))->toBe([$paid->public_id, $contact->public_id])
        ->and($ids(['limit' => 2, 'page' => 2]))->toBe([$contact->public_id, $pull->public_id])
        ->and(accountingJobs('jobs', ['limit' => 1000, 'page' => -3], [$connection->public_id], 'GET')[1]['meta'])->toBe(['total' => 7, 'page' => 1, 'limit' => 100])
        ->and(accountingJobs('jobs', ['state' => 'failed'], [$connection->public_id], 'GET')[1]['meta']['total'])->toBe(1)
        ->and(accountingJobs('jobs', ['from' => 'whenever'], [$connection->public_id], 'GET'))->toBe([422, ['error' => 'The from date must be a date (YYYY-MM-DD).']]);
});

test('one row is shown with every attempt and the link it produced', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection();
    $invoice    = World::invoice();
    World::link($connection, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    World::$provider->fail('pushInvoice', new RuntimeException('timeout'));
    $job = World::processor()->process(World::job($connection, ['local_uuid' => $invoice->uuid]));
    $job->forceFill(['next_attempt_at' => now()])->save();
    World::processor()->process($job);
    $link = AccountingLink::query()->where('local_type', 'invoice')->first();

    [$status, $body] = accountingJobs('job', [], [$job->public_id], 'GET');
    expect($status)->toBe(200)
        ->and($body['job']['id'])->toBe($job->public_id)
        ->and($body['job']['state'])->toBe('succeeded')
        ->and($body['job']['record']['label'])->toBe($invoice->number)
        ->and(array_map(fn (array $log) => [$log['level'], $log['summary'], $log['attempt'], $log['provider_status']], $body['job']['logs']))->toBe([
            ['warning', 'timeout', 1, null],
            ['info', "Invoice {$invoice->number} sent to Fakebooks.", 2, 200],
        ])
        ->and(array_keys($body['job']['logs'][0]))->toBe(['level', 'summary', 'attempt', 'provider_status', 'provider_body', 'correlation_id', 'duration_ms', 'created_at'])
        ->and($body['job']['link'])->toBe([
            'id'              => $link->uuid,
            'local_type'      => 'invoice',
            'local_uuid'      => $invoice->uuid,
            'provider'        => 'fakebooks',
            'connection_id'   => $connection->public_id,
            'state'           => 'synced',
            'state_reason'    => null,
            'external_id'     => $link->external_id,
            'external_number' => $link->external_number,
            'external_url'    => 'https://fakebooks.test/org-1/' . $link->external_id,
            'last_synced_at'  => '2026-06-15T12:00:00.000000Z',
        ]);

    // A pull has no record and no link; by uuid works too; another company's row is not found.
    $pull  = World::job($connection, ['action' => 'pull_payments', 'local_type' => null, 'local_uuid' => null]);
    $other = World::job(World::connection(['company_uuid' => 'company-2']));
    expect(accountingJobs('job', [], [$pull->uuid], 'GET')[1]['job'])->toMatchArray(['record' => null, 'logs' => [], 'link' => null])
        ->and(accountingJobs('job', [], [$other->public_id], 'GET'))->toBe([404, ['error' => 'Not found.']])
        ->and(accountingJobs('retry', [], [$other->public_id])[0])->toBe(404);
});

test('a row, or every failed row, is retried for the person who asked', function () {
    $user       = World::actAs('admin');
    $connection = World::connection();
    $failed     = World::job($connection, ['state' => 'failed', 'attempts' => 8, 'error_message' => 'Bad date']);
    World::job($connection, ['state' => 'failed']);
    World::job($connection, ['state' => 'failed']);

    [$status, $body] = accountingJobs('retry', [], [$failed->public_id]);
    expect($status)->toBe(200)
        ->and($body['job'])->toMatchArray(['id' => $failed->public_id, 'state' => 'queued', 'attempts' => 0, 'error_message' => null, 'triggered_by' => 'user'])
        ->and($failed->refresh()->triggered_by_uuid)->toBe($user->uuid)
        ->and(accountingJobs('retryFailed', [], [$connection->public_id]))->toBe([200, ['queued' => 2]])
        ->and(AccountingSyncJob::query()->where('state', 'failed')->count())->toBe(0);
});

test('a backfill says how many invoices it would send, then queues them', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $user       = World::actAs('admin');
    $connection = World::connection();
    World::invoice(['date' => '2026-03-01']);
    World::invoice(['date' => '2026-05-01']);
    World::invoice(['date' => '2026-01-15']);

    expect(accountingJobs('backfillCount', ['since' => '2026-03-01'], [$connection->public_id], 'GET'))->toBe([200, ['count' => 2]])
        ->and(accountingJobs('backfillCount', [], [$connection->public_id], 'GET'))->toBe([422, ['error' => 'Choose the date to send invoices from (YYYY-MM-DD).']])
        ->and(accountingJobs('backfill', ['since' => 'spring'], [$connection->public_id]))->toBe([422, ['error' => 'The date to send invoices from must be a date (YYYY-MM-DD).']])
        ->and(AccountingSyncJob::query()->count())->toBe(0);

    expect(accountingJobs('backfill', ['since' => '2026-03-01'], [$connection->public_id]))->toBe([200, ['queued' => 2]])
        ->and(AccountingSyncJob::query()->pluck('triggered_by', 'triggered_by_uuid')->all())->toBe([$user->uuid => 'backfill']);

    $connection->forceFill(['status' => AccountingConnection::STATUS_DISCONNECTED])->save();
    expect(accountingJobs('backfill', ['since' => '2026-03-01'], [$connection->public_id]))->toBe([422, ['error' => 'Connect the accounting system before sending invoices to it.']]);
});

// -- One record -----------------------------------------------------------------------------

test('sync now queues an invoice or a payment on every accounting system the company uses', function () {
    $user       = World::actAs('admin');
    $connection = World::connection();
    $invoice    = World::invoice(['status' => 'draft']);
    $payment    = World::payment($invoice);
    World::payment($invoice, ['type' => 'refund', 'public_id' => 'transaction_refund']);
    $foreign = World::invoice(['company_uuid' => 'company-2']);

    [$status, $body] = accountingJobs('sync', ['local_type' => 'invoice', 'id' => $invoice->public_id]);
    expect($status)->toBe(200)
        ->and($body['jobs'])->toHaveCount(1)
        ->and($body['jobs'][0])->toMatchArray(['action' => 'push_invoice', 'local_uuid' => $invoice->uuid, 'state' => 'queued', 'triggered_by' => 'user', 'record' => ['type' => 'invoice', 'id' => $invoice->public_id, 'label' => $invoice->number]])
        ->and(AccountingSyncJob::query()->first()->triggered_by_uuid)->toBe($user->uuid);

    // An invoice is the default type; a uuid works; a provider can be named.
    expect(accountingJobs('sync', ['id' => $invoice->uuid, 'provider' => 'fakebooks'])[1]['jobs'][0]['id'])->toBe($body['jobs'][0]['id'])
        ->and(accountingJobs('sync', ['local_type' => 'payment', 'id' => $payment->uuid])[1]['jobs'][0])->toMatchArray(['action' => 'push_payment', 'local_uuid' => $payment->uuid])
        ->and(accountingJobs('sync', ['id' => $invoice->uuid, 'provider' => 'otherbooks']))->toBe([422, ['error' => 'No accounting system is connected.']])
        ->and(accountingJobs('sync', ['local_type' => 'customer', 'id' => $invoice->customer_uuid]))->toBe([422, ['error' => 'Only invoices and payments can be synced by hand.']])
        ->and(accountingJobs('sync', ['id' => $foreign->uuid]))->toBe([404, ['error' => 'Not found.']])
        ->and(accountingJobs('sync', ['local_type' => 'payment', 'id' => 'transaction_refund'])[0])->toBe(404)
        ->and(accountingJobs('sync', [])[0])->toBe(404);

    // Paused or waiting to be reconnected still takes the request; disconnected does not.
    $connection->forceFill(['status' => AccountingConnection::STATUS_NEEDS_RECONNECT])->save();
    expect(accountingJobs('sync', ['id' => World::invoice()->uuid])[1]['jobs'][0]['state'])->toBe('held');
    $connection->forceFill(['status' => AccountingConnection::STATUS_DISCONNECTED])->save();
    expect(accountingJobs('sync', ['id' => $invoice->uuid])[0])->toBe(422);
});

test('the invoice list asks for the status of a page of records at once', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection();
    $first      = World::invoice();
    $second     = World::invoice();
    $third      = World::invoice();
    $a          = World::link($connection, AccountingLink::TYPE_INVOICE, $first->uuid, ['external_id' => 'inv-1', 'external_number' => 'FB-1', 'last_synced_at' => now()]);
    $b          = World::link($connection, AccountingLink::TYPE_INVOICE, $second->uuid, ['external_id' => null, 'state' => 'failed', 'state_reason' => 'Choose a sales account', 'external_url' => null]);
    World::link($connection, AccountingLink::TYPE_INVOICE, $third->uuid);
    $payment = World::payment($first);
    World::link($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid, ['external_id' => 'pay-1']);
    World::link(World::connection(['company_uuid' => 'company-2']), AccountingLink::TYPE_INVOICE, $first->uuid);

    [$status, $body] = accountingJobs('links', ['local_type' => 'invoice', 'ids' => [$first->uuid, $second->public_id, '', ['nested']]], [], 'GET');
    expect($status)->toBe(200)
        ->and($body['links'])->toBe([
            ['id'             => $a->uuid, 'local_type' => 'invoice', 'local_uuid' => $first->uuid, 'provider' => 'fakebooks', 'connection_id' => $connection->public_id, 'state' => 'synced', 'state_reason' => null,
                'external_id' => 'inv-1', 'external_number' => 'FB-1', 'external_url' => 'https://fakebooks.test/org-1/inv-1', 'last_synced_at' => '2026-06-15T12:00:00.000000Z'],
            ['id'             => $b->uuid, 'local_type' => 'invoice', 'local_uuid' => $second->uuid, 'provider' => 'fakebooks', 'connection_id' => $connection->public_id, 'state' => 'failed', 'state_reason' => 'Choose a sales account',
                'external_id' => null, 'external_number' => null, 'external_url' => null, 'last_synced_at' => null],
        ]);

    expect(accountingJobs('links', ['ids' => []], [], 'GET'))->toBe([200, ['links' => []]])
        ->and(accountingJobs('links', [], [], 'GET'))->toBe([200, ['links' => []]])
        ->and(array_column(accountingJobs('links', ['local_type' => 'payment', 'ids' => [$payment->uuid]], [], 'GET')[1]['links'], 'external_id'))->toBe(['pay-1']);

    // The extension was removed, or the connection deleted: the link still reads, with the address it was given.
    $connection->forceFill(['provider' => 'otherbooks'])->save();
    $a->forceFill(['external_url' => 'https://stored.test/inv-1'])->save();
    $orphan = World::link($connection, AccountingLink::TYPE_INVOICE, World::invoice()->uuid, ['connection_uuid' => 'gone']);
    $links  = accountingJobs('links', ['ids' => [$first->uuid, $orphan->local_uuid]], [], 'GET')[1]['links'];
    expect($links[0])->toMatchArray(['provider' => 'otherbooks', 'external_url' => 'https://stored.test/inv-1'])
        ->and($links[1])->toMatchArray(['provider' => null, 'connection_id' => null]);
});

test('a conflict is settled from the invoice: overwrite, recreate or stop', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $link       = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['state' => 'needs_attention', 'state_reason' => 'Changed there.', 'external_updated_at' => now()]);

    [$status, $body] = accountingJobs('resolveLink', ['action' => 'overwrite'], [$link->uuid]);
    expect($status)->toBe(200)
        ->and($body['link'])->toMatchArray(['id' => $link->uuid, 'state' => 'pending', 'state_reason' => null])
        ->and(AccountingSyncJob::query()->first()->only(['action', 'triggered_by']))->toBe(['action' => 'push_invoice', 'triggered_by' => 'user']);

    expect(accountingJobs('resolveLink', ['action' => 'stop'], [$link->uuid])[1]['link']['state'])->toBe('skipped')
        ->and(accountingJobs('resolveLink', ['action' => 'recreate'], [$link->uuid])[1]['link'])->toMatchArray(['state' => 'pending', 'external_id' => null])
        ->and(accountingJobs('resolveLink', [], [$link->uuid]))->toBe([422, ['error' => 'Choose overwrite, stop or recreate.']])
        ->and(accountingJobs('resolveLink', ['action' => 'stop'], ['no-such-link'])[0])->toBe(404);

    $foreign = World::link(World::connection(['company_uuid' => 'company-2']), AccountingLink::TYPE_INVOICE, 'invoice-x');
    expect(accountingJobs('resolveLink', ['action' => 'stop'], [$foreign->uuid])[0])->toBe(404);
});

// -- The provider's callback ----------------------------------------------------------------

test('the callback connects and sends the browser back to the console', function () {
    config()->set('fleetbase.console.host', 'console.example.test');
    $url = World::connections()->startAuthorization('fakebooks', World::COMPANY, 'user-1');
    parse_str(parse_url($url, PHP_URL_QUERY), $sent);
    World::actAs(null);

    expect(accountingCallback(['code' => 'abc', 'state' => $sent['state']]))->toBe([302, 'https://console.example.test/ledger/settings/accounting-sync', ['provider' => 'fakebooks', 'status' => 'connected']])
        ->and(AccountingConnection::query()->first()->status)->toBe(AccountingConnection::STATUS_CONNECTED);

    // Several organisations: back to the console to choose, at the page the user started from.
    World::$provider->authorization = new AuthorizationResult(new TokenSet('a'), [new Tenant('org-1', 'Acme Books'), new Tenant('org-2', 'Acme Europe')]);
    $url                            = World::connections()->startAuthorization('fakebooks', 'company-2', 'user-1', '/ledger/billing/invoices?view=list');
    parse_str(parse_url($url, PHP_URL_QUERY), $sent);
    expect(accountingCallback(['code' => 'abc', 'state' => $sent['state']]))->toBe([302, 'https://console.example.test/ledger/billing/invoices', ['view' => 'list', 'provider' => 'fakebooks', 'status' => 'pending']]);

    config()->set('fleetbase.console.host', null);
});

test('a callback that fails still lands in the console, with a sentence and never a stack trace', function () {
    config()->set('fleetbase.console.host', 'console.example.test');

    // An unknown or used-up state.
    expect(accountingCallback(['code' => 'abc', 'state' => 'forged']))->toBe([302, 'https://console.example.test/ledger/settings/accounting-sync', [
        'provider' => 'fakebooks', 'status' => 'error', 'message' => 'This connection request has expired or was already used. Start again from Accounting sync.',
    ]]);

    // The user said no at the provider: the page they started from, and the provider's reason.
    World::$provider->fail('handleCallback', AccountingSyncException::giveUp('You declined access.', 'access_denied'));
    $url = World::connections()->startAuthorization('fakebooks', World::COMPANY, 'user-1', '/ledger/billing/invoices');
    parse_str(parse_url($url, PHP_URL_QUERY), $sent);
    expect(accountingCallback(['error' => 'access_denied', 'state' => $sent['state']]))->toBe([302, 'https://console.example.test/ledger/billing/invoices', ['provider' => 'fakebooks', 'status' => 'error', 'message' => 'You declined access.']])
        ->and(AccountingConnection::query()->count())->toBe(0);

    // Something nobody planned for: logged, and the browser gets a plain sentence.
    $broken = new class(World::$registry, World::states(), World::queue()) extends ConnectionManager {
        public function completeAuthorization(string $provider, array $query, ?string &$redirectTo = null): AccountingConnection
        {
            throw new RuntimeException('SQLSTATE[HY000] at /var/www/secret/path.php');
        }
    };
    [$status, $location, $params] = accountingCallback(['state' => 'x'], 'fake<books>"', $broken);
    expect($status)->toBe(302)
        ->and($location)->toBe('https://console.example.test/ledger/settings/accounting-sync')
        ->and($params)->toBe(['provider' => 'fakebooks', 'status' => 'error', 'message' => 'The connection could not be completed. Try again.'])
        ->and(World::logged('error'))->toBe(['[Accounting sync] The connection callback failed.']);

    config()->set('fleetbase.console.host', null);
});

// -- What the rest of Ledger sees -----------------------------------------------------------

test('an invoice reaches its accounting links, and only when asked', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $link       = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['external_id' => 'inv-1']);
    // A customer or payment that happens to share nothing with the invoice is not its link.
    World::link($connection, AccountingLink::TYPE_CUSTOMER, $invoice->uuid, ['external_id' => 'contact-1']);
    World::link($connection, AccountingLink::TYPE_INVOICE, World::invoice()->uuid);

    $loaded = Fleetbase\Ledger\Models\Invoice::query()->where('uuid', $invoice->uuid)->first();

    expect($loaded->relationLoaded('accountingLinks'))->toBeFalse()
        ->and($loaded->accountingLinks->pluck('uuid')->all())->toBe([$link->uuid])
        ->and(Fleetbase\Ledger\Models\Invoice::query()->with('accountingLinks')->where('uuid', $invoice->uuid)->first()->accountingLinks)->toHaveCount(1);
});

test('the permission schema has view and manage for accounting sync, and nothing else', function () {
    $schema   = new Fleetbase\Ledger\Auth\Schemas\Ledger();
    $resource = collect($schema->resources)->firstWhere('name', 'accounting-sync');
    $policies = collect($schema->policies)->mapWithKeys(fn (array $policy) => [$policy['name'] => array_values(array_filter($policy['permissions'], fn (string $permission) => str_ends_with($permission, ' accounting-sync')))]);

    expect($resource)->toBe(['name' => 'accounting-sync', 'actions' => ['manage'], 'remove_actions' => ['create', 'update', 'delete', 'list', 'see']])
        ->and($policies->filter()->all())->toBe([
            'InvoiceManager'        => ['view accounting-sync'],
            'FinancialReporter'     => ['view accounting-sync'],
            'LedgerSettingsManager' => ['view accounting-sync', 'manage accounting-sync'],
            'LedgerReadOnly'        => ['view accounting-sync'],
        ]);
});
