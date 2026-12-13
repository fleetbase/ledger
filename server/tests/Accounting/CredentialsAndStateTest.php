<?php

use Fleetbase\Ledger\Accounting\AccountingCredentials;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\Contracts\DescribesCredentialSource;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\Services\OAuthStateService;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingOAuthState;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Fleetbase\Ledger\Tests\Accounting\FakeAccountingProvider;
use Illuminate\Support\Carbon;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

test('a state token is stored only as a hash, carries who started it and works once', function () {
    $states = new OAuthStateService();
    $token  = $states->issue('fakebooks', World::COMPANY, 'user-1', '/ledger/settings/accounting-sync');
    $row    = AccountingOAuthState::query()->first();

    expect(strlen($token))->toBe(64)
        ->and($row->token_hash)->toBe(hash('sha256', $token))
        ->and(World::$capsule->table('ledger_accounting_oauth_states')->where('token_hash', $token)->exists())->toBeFalse()
        ->and($row->expires_at->diffInMinutes(now(), true))->toBeGreaterThan(9)
        ->and($row->isUsable())->toBeTrue();

    $consumed = $states->consume($token, 'fakebooks');
    expect($consumed->company_uuid)->toBe(World::COMPANY)
        ->and($consumed->user_uuid)->toBe('user-1')
        ->and($consumed->redirect_to)->toBe('/ledger/settings/accounting-sync')
        ->and($consumed->consumed_at)->not->toBeNull()
        ->and($states->consume($token, 'fakebooks'))->toBeNull();
});

test('a state token is refused when empty, unknown, expired or issued for another provider', function () {
    $states = new OAuthStateService();

    expect($states->consume(null))->toBeNull()
        ->and($states->consume(''))->toBeNull()
        ->and($states->consume('nope'))->toBeNull();

    $other = $states->issue('fakebooks', World::COMPANY);
    expect($states->consume($other, 'otherbooks'))->toBeNull()
        ->and($states->consume($other))->not->toBeNull();

    $late = $states->issue('fakebooks', World::COMPANY);
    Carbon::setTestNow(now()->addMinutes(OAuthStateService::LIFETIME_MINUTES + 1));
    expect($states->consume($late, 'fakebooks'))->toBeNull();
});

test('pruning removes expired and used state tokens and keeps live ones', function () {
    $states = new OAuthStateService();
    $states->consume($states->issue('fakebooks', World::COMPANY));
    $states->issue('fakebooks', World::COMPANY);
    Carbon::setTestNow(now()->addMinutes(11));
    $live = $states->issue('fakebooks', World::COMPANY);

    expect($states->prune())->toBe(2)
        ->and(World::$capsule->table('ledger_accounting_oauth_states')->count())->toBe(1)
        ->and($states->consume($live))->not->toBeNull();
});

test('app credentials are saved encrypted, read back, and masked for the admin screen', function () {
    $fields = World::$provider->fields;

    expect(AccountingCredentials::app('fakebooks'))->toBeNull()
        ->and(AccountingCredentials::masked('fakebooks', $fields))->toBe(['client_id' => null, 'client_secret' => null])
        ->and(AccountingCredentials::source(World::$provider))->toBe('env');

    World::$provider->configured = false;
    expect(AccountingCredentials::source(World::$provider))->toBe('none');

    AccountingCredentials::saveApp('fakebooks', ['client_id' => ' abc ', 'client_secret' => 'shh', 'ignored' => 'x'], $fields);
    $raw = World::$capsule->table('ledger_accounting_credentials')->first();

    expect(AccountingCredentials::app('fakebooks'))->toBe(['client_id' => 'abc', 'client_secret' => 'shh'])
        ->and($raw->company_uuid)->toBeNull()
        ->and($raw->kind)->toBe(AccountingCredential::KIND_APP)
        ->and($raw->secrets)->not->toContain('shh')
        ->and(AccountingCredentials::masked('fakebooks', $fields))->toBe(['client_id' => 'abc', 'client_secret' => AccountingCredentials::MASK])
        ->and(AccountingCredentials::source(World::$provider))->toBe('saved');
});

test('a provider that knows where its app credentials come from is believed', function () {
    $provider = new class extends FakeAccountingProvider implements DescribesCredentialSource {
        public function credentialSource(): string
        {
            return 'env';
        }
    };
    AccountingCredentials::saveApp('fakebooks', ['client_id' => 'abc', 'client_secret' => 'shh'], $provider->fields);

    expect(AccountingCredentials::source($provider))->toBe('env')
        ->and(AccountingCredentials::source(World::$provider))->toBe('saved');
});

test('saving app credentials keeps a secret that came back empty or masked, and clears other fields left empty', function () {
    $fields = World::$provider->fields;
    AccountingCredentials::saveApp('fakebooks', ['client_id' => 'abc', 'client_secret' => 'shh'], $fields);

    AccountingCredentials::saveApp('fakebooks', ['client_id' => 'def', 'client_secret' => AccountingCredentials::MASK], $fields);
    expect(AccountingCredentials::app('fakebooks'))->toBe(['client_id' => 'def', 'client_secret' => 'shh']);

    AccountingCredentials::saveApp('fakebooks', ['client_id' => '', 'client_secret' => ''], $fields);
    expect(AccountingCredentials::app('fakebooks'))->toBe(['client_secret' => 'shh']);

    // Only the fields sent are touched, and without a field list every key sent is taken.
    AccountingCredentials::saveApp('fakebooks', ['client_secret' => 'new'], $fields);
    AccountingCredentials::saveApp('fakebooks', ['realm' => 7]);
    expect(AccountingCredentials::app('fakebooks'))->toBe(['client_secret' => 'new', 'realm' => 7])
        ->and(World::$capsule->table('ledger_accounting_credentials')->count())->toBe(1);
});

test('tokens are one encrypted row per company and provider, replaced on reconnecting', function () {
    expect(AccountingCredentials::tokens(World::COMPANY, 'fakebooks'))->toBeNull();

    $first = AccountingCredentials::storeTokens(World::COMPANY, 'fakebooks', new TokenSet('a-1', 'r-1', now()->addHour(), now()->addDays(60), ['read'], 'sub-1', ['realm' => '9']));
    $raw   = World::$capsule->table('ledger_accounting_credentials')->first();

    expect($first->kind)->toBe(AccountingCredential::KIND_TOKEN)
        ->and($raw->access_token)->not->toContain('a-1')
        ->and($raw->refresh_token)->not->toContain('r-1')
        ->and($first->toArray())->not->toHaveKeys(['access_token', 'refresh_token', 'secrets'])
        ->and($first->refreshed_at)->not->toBeNull();

    $second = AccountingCredentials::storeTokens(World::COMPANY, 'fakebooks', new TokenSet('a-2'));
    $stored = AccountingCredentials::tokens(World::COMPANY, 'fakebooks');

    expect($second->uuid)->toBe($first->uuid)
        ->and($stored->access_token)->toBe('a-2')
        ->and($stored->refresh_token)->toBeNull()
        ->and($stored->refresh_expires_at)->toBeNull()
        ->and($stored->scopes)->toBeNull()
        ->and($stored->subject)->toBeNull()
        ->and($stored->meta)->toBeNull();

    AccountingCredentials::storeTokens('another-company', 'fakebooks', new TokenSet('b-1'));
    AccountingCredentials::forgetTokens(World::COMPANY, 'fakebooks');

    expect(AccountingCredentials::tokens(World::COMPANY, 'fakebooks'))->toBeNull()
        ->and(AccountingCredentials::tokens('another-company', 'fakebooks'))->not->toBeNull()
        ->and(World::$capsule->table('ledger_accounting_credentials')->count())->toBe(1);
});

test('the idempotency key is 40 hex characters, steady for a job and payload, and only set during a push', function () {
    $job         = new AccountingSyncJob();
    $job->uuid   = 'job-1';
    $other       = new AccountingSyncJob();
    $other->uuid = 'job-2';
    $key         = AccountingSync::keyFor($job, 'invoice:abc');

    expect($key)->toMatch('/^[a-f0-9]{40}$/')
        ->and(AccountingSync::keyFor($job, 'invoice:abc'))->toBe($key)
        ->and(AccountingSync::keyFor($job, 'invoice:abd'))->not->toBe($key)
        ->and(AccountingSync::keyFor($other, 'invoice:abc'))->not->toBe($key)
        ->and(AccountingSync::idempotencyKey())->toBeNull()
        ->and(AccountingSync::job())->toBeNull();

    $seen = AccountingSync::during($job, $key, function () use ($other) {
        $inner = AccountingSync::during($other, 'inner', fn () => [AccountingSync::idempotencyKey(), AccountingSync::job()->uuid]);

        return [AccountingSync::idempotencyKey(), AccountingSync::job()->uuid, $inner];
    });
    expect($seen)->toBe([$key, 'job-1', ['inner', 'job-2']]);

    try {
        AccountingSync::during($job, $key, fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }
    expect(AccountingSync::idempotencyKey())->toBeNull()
        ->and(AccountingSync::job())->toBeNull();
});

test('a connection keeps what its provider remembers apart from its options, and saves only that', function () {
    $connection = World::connection(['provider_options' => ['invoice_status' => 'DRAFT']]);

    expect($connection->public_id)->toStartWith('accounting_')
        ->and($connection->state('cursor'))->toBeNull()
        ->and($connection->state('cursor', 'start'))->toBe('start');

    // Something else is dirty: remembering must not save it.
    $connection->external_name = 'Unsaved name';
    expect($connection->rememberState('cursor.payments', 'p-9'))->toBe($connection);
    $connection->rememberState('minor_version', 75);

    $fresh = AccountingConnection::query()->where('uuid', $connection->uuid)->first();
    expect($fresh->state('cursor.payments'))->toBe('p-9')
        ->and($fresh->state('minor_version'))->toBe(75)
        ->and($fresh->external_name)->toBe('Acme Books')
        ->and($fresh->option('invoice_status'))->toBe('DRAFT')
        ->and($connection->isDirty('provider_state'))->toBeFalse()
        ->and($connection->isDirty('external_name'))->toBeTrue();

    // On a connection that is not saved yet it only sets the attribute.
    $new = (new AccountingConnection())->rememberState('a', 1);
    expect($new->state('a'))->toBe(1)->and($new->exists)->toBeFalse();
});

test('a sync log note is trimmed, and a daily note is written once a day', function () {
    $connection = World::connection();

    $note = AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_ERROR, str_repeat('x', 900), ['provider_body' => str_repeat('b', 5000), 'provider_status' => 400]);
    expect(mb_strlen($note->summary))->toBeLessThanOrEqual(AccountingSyncLog::SUMMARY_LIMIT)
        ->and(strlen($note->provider_body))->toBe(AccountingSyncLog::BODY_LIMIT)
        ->and($note->provider_status)->toBe(400)
        ->and($note->company_uuid)->toBe(World::COMPANY)
        ->and($note->connection_uuid)->toBe($connection->uuid);

    expect(AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, 'Look at this', [], true))->not->toBeNull()
        ->and(AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, 'Look at this', [], true))->toBeNull()
        ->and(AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, 'Look at this'))->not->toBeNull();

    Carbon::setTestNow(now()->addDays(2));
    expect(AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, 'Look at this', [], true))->not->toBeNull();
});

test('a sync job has a short public id and the queue knows the conflict codes', function () {
    $job = World::job(World::connection());

    expect($job->public_id)->toStartWith('sync_')
        ->and($job->isOpen())->toBeTrue()
        ->and([SyncError::CODE_CHANGED_THERE, SyncError::CODE_DELETED_THERE, SyncError::CODE_LOCKED_THERE])->toBe(['changed_there', 'deleted_there', 'locked_there']);
});
