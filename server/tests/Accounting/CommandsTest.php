<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Console\Commands\PruneSyncLogs;
use Fleetbase\Ledger\Accounting\Console\Commands\PullPayments;
use Fleetbase\Ledger\Accounting\Console\Commands\RefreshReference;
use Fleetbase\Ledger\Accounting\Console\Commands\RefreshTokens;
use Fleetbase\Ledger\Accounting\Console\Commands\SweepSyncQueue;
use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\Jobs\ProcessAccountingSyncJob;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

/** Run a command the way the scheduler would, and hand back what it printed. */
function accountingCommand(string $class): string
{
    /** @var Command $command */
    $command = new $class();
    $command->setLaravel(Container::getInstance());
    $tester = new CommandTester($command);

    expect($tester->execute([]))->toBe(0);

    return trim($tester->getDisplay());
}

test('the commands are named as the schedule calls them', function () {
    expect(array_map(fn (string $class) => (new $class())->getName(), [SweepSyncQueue::class, PullPayments::class, RefreshReference::class, RefreshTokens::class, PruneSyncLogs::class]))->toBe([
        'ledger:accounting:sweep', 'ledger:accounting:pull-payments', 'ledger:accounting:refresh-reference', 'ledger:accounting:refresh-tokens', 'ledger:accounting:prune-logs',
    ]);
});

test('the sweep dispatches every row that is due', function () {
    $connection = World::connection();
    $due        = World::job($connection);
    World::job($connection, ['next_attempt_at' => now()->addMinutes(5)]);
    World::job(World::connection(['company_uuid' => 'paused', 'status' => AccountingConnection::STATUS_PAUSED]));

    expect(accountingCommand(SweepSyncQueue::class))->toBe('Dispatched 1 accounting sync job(s).')
        ->and(array_map(fn ($job) => $job->syncJobUuid, World::$bus->of(ProcessAccountingSyncJob::class)))->toBe([$due->uuid]);
});

test('a payment pull is queued for each connected connection that pulls, and nothing is said about the rest', function () {
    $pulls = World::connection();
    World::connection(['company_uuid' => 'c-off', 'settings' => ['pull_payments' => false]]);
    World::connection(['company_uuid' => 'c-paused', 'status' => AccountingConnection::STATUS_PAUSED]);
    World::connection(['company_uuid' => 'c-broken', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT]);
    World::connection(['company_uuid' => 'c-uninstalled', 'provider' => 'otherbooks']);

    expect(accountingCommand(PullPayments::class))->toBe('Queued a payment pull for 1 connection(s).');

    $job = AccountingSyncJob::query()->first();
    expect(AccountingSyncJob::query()->count())->toBe(1)
        ->and($job->only(['connection_uuid', 'action', 'local_type', 'local_uuid', 'triggered_by', 'state']))->toBe([
            'connection_uuid' => $pulls->uuid, 'action' => AccountingSyncJob::ACTION_PULL_PAYMENTS, 'local_type' => null, 'local_uuid' => null, 'triggered_by' => AccountingSyncJob::TRIGGER_SCHEDULE, 'state' => 'queued',
        ])
        ->and(AccountingSyncLog::query()->count())->toBe(0)
        ->and(World::logged())->toBe([]);

    // A quarter of an hour later the same row goes round again.
    $job->forceFill(['state' => AccountingSyncJob::STATE_SUCCEEDED])->save();
    accountingCommand(PullPayments::class);
    expect(AccountingSyncJob::query()->count())->toBe(1)
        ->and($job->refresh()->state)->toBe(AccountingSyncJob::STATE_QUEUED);

    // A provider that cannot report payments: no pull at all.
    World::$provider->capabilities[Capability::PULL_PAYMENTS] = false;
    $job->forceFill(['state' => AccountingSyncJob::STATE_SUCCEEDED])->save();
    expect(accountingCommand(PullPayments::class))->toBe('Queued a payment pull for 0 connection(s).')
        ->and($job->refresh()->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED);
});

test('the daily refresh fetches the lists of every connected connection and carries on past one that fails', function () {
    $first = World::connection();
    World::connection(['company_uuid' => 'c-second']);
    World::connection(['company_uuid' => 'c-uninstalled', 'provider' => 'otherbooks']);
    World::connection(['company_uuid' => 'c-paused', 'status' => AccountingConnection::STATUS_PAUSED]);
    World::$provider->reference = [ReferenceKind::CURRENCY => [new ReferenceItem('USD', 'US Dollar', 'USD')]];
    World::$provider->fail('fetchReferenceData', new RuntimeException('502 from the provider'));

    $output = accountingCommand(RefreshReference::class);

    expect($output)->toContain("Could not refresh {$first->public_id}: 502 from the provider")
        ->and($output)->toContain('Refreshed the lists of 1 connection(s).')
        ->and(World::logged('warning'))->toBe(['[Accounting sync] The provider lists could not be refreshed.'])
        ->and(World::$capsule->table('ledger_accounting_reference')->pluck('company_uuid')->all())->toBe(['c-second']);
});

test('tokens are refreshed when the access token, or a refresh token with a known expiry, is about to run out, or after a month', function (array $tokens, bool $due) {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $at         = fn (?string $offset) => $offset === null ? null : now()->modify($offset);
    $credential = new AccountingCredential();
    $credential->forceFill(['expires_at' => $at($tokens[0]), 'refresh_expires_at' => $at($tokens[1]), 'refreshed_at' => $at($tokens[2])]);

    expect(RefreshTokens::isDue($credential))->toBe($due);
})->with([
    'nothing is close'                      => [['+2 days', '+60 days', '-3 days'], false],
    'no expiry known, refreshed recently'   => [[null, null, '-29 days'], false],
    'access token runs out within a day'    => [['+23 hours', '+60 days', '-1 day'], true],
    'access token already ran out'          => [['-1 hour', null, '-1 day'], true],
    'refresh token runs out in 13 days'     => [['+2 days', '+13 days', '-1 day'], true],
    'refresh token runs out in 15 days'     => [['+2 days', '+15 days', '-1 day'], false],
    'not refreshed for over 30 days'        => [['+2 days', null, '-31 days'], true],
    'never refreshed'                       => [['+2 days', null, null], true],
]);

test('the daily token refresh renews what is due and leaves the rest alone', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $fresh    = World::connection(['company_uuid' => 'c-fresh'], new TokenSet('a', 'r', now()->addDays(2), now()->addDays(60)));
    $lapsing  = World::connection(['company_uuid' => 'c-lapsing', 'status' => AccountingConnection::STATUS_PAUSED], new TokenSet('a', 'r', now()->addDays(2), now()->addDays(10)));
    $pending  = World::connection(['company_uuid' => 'c-pending', 'status' => AccountingConnection::STATUS_PENDING], new TokenSet('a', 'r', now()->addHour()));
    World::connection(['company_uuid' => 'c-broken', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT], new TokenSet('a', 'r', now()->subHour()));
    World::connection(['company_uuid' => 'c-gone', 'status' => AccountingConnection::STATUS_DISCONNECTED], new TokenSet('a', 'r', now()->subHour()));
    World::connection(['company_uuid' => 'c-uninstalled', 'provider' => 'otherbooks'], new TokenSet('a', 'r', now()->subHour()));
    World::connection(['company_uuid' => 'c-no-tokens'], null, false);
    World::connection(['company_uuid' => 'c-lost-tokens', 'credential_uuid' => 'gone'], null, false);

    expect(accountingCommand(RefreshTokens::class))->toBe('Refreshed the tokens of 2 connection(s).')
        ->and(array_map(fn ($call) => $call['arguments'][0]->company_uuid, World::$provider->callsTo('refresh')))->toEqualCanonicalizing(['c-lapsing', 'c-pending'])
        ->and($lapsing->credential->refresh()->access_token)->toBe('access-2')
        ->and($pending->credential->refresh()->access_token)->toBe('access-2')
        ->and($fresh->credential->refresh()->access_token)->toBe('a');
});

test('a token the provider refuses marks its connection, and the others are still refreshed', function () {
    $refused = World::connection(['company_uuid' => 'c-1'], new TokenSet('a', 'r', now()->subHour()));
    $fine    = World::connection(['company_uuid' => 'c-2'], new TokenSet('a', 'r', now()->subHour()));
    World::$provider->fail('refresh', AccountingSyncException::reauthorise('The refresh token has expired.'));

    $output = accountingCommand(RefreshTokens::class);

    expect($output)->toContain("Could not refresh the tokens of {$refused->public_id}: The refresh token has expired.")
        ->and($output)->toContain('Refreshed the tokens of 1 connection(s).')
        ->and($refused->refresh()->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT)
        ->and($fine->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED)
        ->and(World::logged('warning'))->toContain('[Accounting sync] Tokens could not be refreshed.');
});

test('pruning deletes log lines and finished jobs older than 90 days, and connection requests that are spent', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection();
    $old        = now()->subDays(PruneSyncLogs::KEEP_DAYS + 1);
    $recent     = now()->subDays(PruneSyncLogs::KEEP_DAYS - 1);

    $keptLog = AccountingSyncLog::note($connection, 'info', 'recent');
    $oldLog  = AccountingSyncLog::note($connection, 'info', 'old');
    World::$capsule->table('ledger_accounting_sync_logs')->where('uuid', $keptLog->uuid)->update(['created_at' => $recent]);
    World::$capsule->table('ledger_accounting_sync_logs')->where('uuid', $oldLog->uuid)->update(['created_at' => $old]);

    $kept = [
        World::job($connection, ['state' => AccountingSyncJob::STATE_SUCCEEDED, 'updated_at' => $recent])->uuid,
        // Still open, however old: it has not happened yet.
        World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED, 'updated_at' => $old])->uuid,
        World::job($connection, ['state' => AccountingSyncJob::STATE_HELD, 'updated_at' => $old])->uuid,
    ];
    foreach ([AccountingSyncJob::STATE_SUCCEEDED, AccountingSyncJob::STATE_SKIPPED, AccountingSyncJob::STATE_FAILED, AccountingSyncJob::STATE_CANCELLED] as $state) {
        World::job($connection, ['state' => $state, 'updated_at' => $old]);
    }

    World::states()->consume(World::states()->issue('fakebooks', World::COMPANY));
    World::states()->issue('fakebooks', World::COMPANY);

    expect(accountingCommand(PruneSyncLogs::class))->toBe('Deleted 1 log line(s), 4 finished job(s) and 1 connection request(s).')
        ->and(World::$capsule->table('ledger_accounting_sync_logs')->pluck('summary')->all())->toBe(['recent'])
        ->and(World::$capsule->table('ledger_accounting_sync_jobs')->pluck('uuid')->all())->toEqualCanonicalizing($kept)
        ->and(World::$capsule->table('ledger_accounting_oauth_states')->count())->toBe(1);
});
