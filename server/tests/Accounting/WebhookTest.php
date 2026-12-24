<?php

use Fleetbase\Ledger\Accounting\Console\Commands\PullPayments;
use Fleetbase\Ledger\Http\Controllers\Public\AccountingWebhookController;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Fleetbase\Ledger\Tests\Accounting\FakeWebhookProvider;
use Illuminate\Console\Command;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\Console\Tester\CommandTester;

beforeEach(fn () => World::boot(new FakeWebhookProvider()));
afterEach(fn () => World::tearDown());

/** Deliver a webhook to a provider's route, and hand back [status, body]. */
function accountingWebhook(string $provider = 'fakebooks', string $body = '{"event":"payment"}', string $signature = 'valid'): array
{
    $request  = Request::create('/ledger/accounting/' . $provider . '/webhook', 'POST', [], [], [], ['HTTP_X_FAKE_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
    $response = Container::getInstance()->make(AccountingWebhookController::class)->handle($request, $provider);

    return [$response->getStatusCode(), World::json($response)];
}

/** Run the scheduled pull command and hand back what it printed. */
function accountingPullCommand(): string
{
    /** @var Command $command */
    $command = new PullPayments();
    $command->setLaravel(Container::getInstance());
    $tester = new CommandTester($command);
    $tester->execute([]);

    return trim($tester->getDisplay());
}

/** The pull rows, as connection uuid => [state, triggered by]. */
function accountingPulls(): array
{
    return AccountingSyncJob::query()->where('action', AccountingSyncJob::ACTION_PULL_PAYMENTS)->get()
        ->mapWithKeys(fn (AccountingSyncJob $job) => [$job->connection_uuid => [$job->state, $job->triggered_by]])->all();
}

// -- The webhook ----------------------------------------------------------------------------

test('a genuine webhook queues a payment pull for every connection to the tenants it names', function () {
    $first  = World::connection();
    $second = World::connection(['company_uuid' => 'c-same-org']);
    World::connection(['company_uuid' => 'c-other-org', 'external_id' => 'org-2']);

    expect(accountingWebhook())->toBe([200, ['message' => 'Received.']])
        ->and(accountingPulls())->toBe([
            $first->uuid  => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_WEBHOOK],
            $second->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_WEBHOOK],
        ])
        ->and(array_column(World::$provider->calls, 'method'))->toBe(['verifyWebhook', 'webhookTenants'])
        ->and(World::$provider->calls[0]['arguments'])->toBe(['{"event":"payment"}']);
});

test('a webhook delivered again, or a burst of them, still leaves one pull per connection', function () {
    $connection = World::connection();

    accountingWebhook();
    accountingWebhook();
    accountingWebhook();

    expect(accountingPulls())->toBe([$connection->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_WEBHOOK]]);
});

test('a connection that is paused or needs reconnecting keeps the pull for later; one that is off, pending or gone does not get one', function () {
    $paused   = World::connection(['company_uuid' => 'c-paused', 'status' => AccountingConnection::STATUS_PAUSED]);
    $reauth   = World::connection(['company_uuid' => 'c-reauth', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT]);
    World::connection(['company_uuid' => 'c-off', 'settings' => ['pull_payments' => false]]);
    World::connection(['company_uuid' => 'c-pending', 'status' => AccountingConnection::STATUS_PENDING]);
    World::connection(['company_uuid' => 'c-gone', 'status' => AccountingConnection::STATUS_DISCONNECTED]);
    World::connection(['company_uuid' => 'c-other-provider', 'provider' => 'otherbooks']);

    expect(accountingWebhook()[0])->toBe(200)
        ->and(accountingPulls())->toBe([
            $paused->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_WEBHOOK],
            $reauth->uuid => [AccountingSyncJob::STATE_HELD, AccountingSyncJob::TRIGGER_WEBHOOK],
        ]);
});

test('tenant ids are compared as strings, and blanks or repeats are ignored', function () {
    $connection                 = World::connection(['external_id' => '9130']);
    World::$provider->tenants   = [9130, '9130', '', null, 'unknown-org'];

    expect(accountingWebhook())->toBe([200, ['message' => 'Received.']])
        ->and(accountingPulls())->toBe([$connection->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_WEBHOOK]]);
});

test('a webhook that does not verify is refused before anything in it is read', function () {
    World::connection();

    expect(accountingWebhook(signature: 'forged'))->toBe([400, ['message' => 'Signature verification failed.']])
        ->and(accountingPulls())->toBe([])
        ->and(array_column(World::$provider->calls, 'method'))->toBe(['verifyWebhook'])
        ->and(World::logged('warning'))->toBe(['[Accounting sync] A webhook failed verification.']);
});

test('a verification that throws counts as a failed one', function () {
    World::connection();
    World::$provider->verifyFails = new RuntimeException('No verifier token.');

    expect(accountingWebhook())->toBe([400, ['message' => 'Signature verification failed.']])
        ->and(accountingPulls())->toBe([]);
});

test('a webhook whose tenants cannot be read is still answered 200, so the provider does not resend it forever', function () {
    World::connection();
    World::$provider->tenantsFail = new RuntimeException('Not JSON.');

    expect(accountingWebhook())->toBe([200, ['message' => 'Received.']])
        ->and(accountingPulls())->toBe([])
        ->and(World::logged('error'))->toBe(['[Accounting sync] A verified webhook could not be read.']);
});

test('a provider that is not installed, or that takes no webhooks, has no webhook', function () {
    World::boot();
    World::connection();

    expect(accountingWebhook())->toBe([404, ['message' => 'Not found.']])
        ->and(accountingWebhook('otherbooks'))->toBe([404, ['message' => 'Not found.']])
        ->and(accountingPulls())->toBe([]);
});

test('a body larger than any webhook is refused unread', function () {
    World::connection();

    expect(accountingWebhook(body: str_repeat('x', AccountingWebhookController::MAX_BYTES + 1)))->toBe([413, ['message' => 'Too large.']])
        ->and(World::$provider->calls)->toBe([])
        ->and(accountingPulls())->toBe([]);
});

test('a provider whose webhooks are not set up has no webhook, and nothing is logged', function () {
    World::connection();
    World::$provider->ready = false;

    expect(accountingWebhook(signature: 'forged'))->toBe([404, ['message' => 'Not found.']])
        ->and(World::$provider->calls)->toBe([])
        ->and(World::logged())->toBe([])
        ->and(accountingPulls())->toBe([]);
});

test('a body that says it is larger than any webhook is refused before it is read', function () {
    World::connection();
    $request = Request::create('/ledger/accounting/fakebooks/webhook', 'POST', [], [], [], ['HTTP_X_FAKE_SIGNATURE' => 'valid', 'CONTENT_LENGTH' => (string) (AccountingWebhookController::MAX_BYTES + 1)], '{}');

    $response = Container::getInstance()->make(AccountingWebhookController::class)->handle($request, 'fakebooks');

    expect($response->getStatusCode())->toBe(413)
        ->and(World::$provider->calls)->toBe([]);
});

test('a connection pulled within the last minute gets its next pull a minute after that one, so replays cost one pull a minute', function () {
    Carbon\Carbon::setTestNow('2026-12-21 12:00:00');
    $recent = World::connection(['last_pulled_at' => now()->subSeconds(10)]);
    $older  = World::connection(['company_uuid' => 'c-older', 'last_pulled_at' => now()->subMinutes(2)]);

    accountingWebhook();
    accountingWebhook();

    $rows = AccountingSyncJob::query()->where('action', AccountingSyncJob::ACTION_PULL_PAYMENTS)->get()->keyBy('connection_uuid');
    expect($rows)->toHaveCount(2)
        ->and($rows[$recent->uuid]->next_attempt_at->toDateTimeString())->toBe('2026-12-21 12:00:50')
        ->and($rows[$older->uuid]->next_attempt_at->toDateTimeString())->toBe('2026-12-21 12:00:00')
        ->and(array_values(array_unique(array_map(fn ($job) => $job->syncJobUuid, World::$bus->jobs))))->toBe([$rows[$older->uuid]->uuid]);

    // A pull that already ran and finished goes round again, still not before the minute is up.
    $rows[$recent->uuid]->forceFill(['state' => AccountingSyncJob::STATE_SUCCEEDED, 'next_attempt_at' => null])->save();
    accountingWebhook();

    expect($rows[$recent->uuid]->fresh()->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and($rows[$recent->uuid]->fresh()->next_attempt_at->toDateTimeString())->toBe('2026-12-21 12:00:50');
    Carbon\Carbon::setTestNow();
});

test('a failure while queueing is logged and answered 200, so the provider does not resend it forever', function () {
    World::connection();
    Container::getInstance()->instance(Fleetbase\Ledger\Accounting\Services\SyncQueue::class, new class extends Fleetbase\Ledger\Accounting\Services\SyncQueue {
        public function enqueue(AccountingConnection $connection, string $action, ?string $localType = null, ?string $localUuid = null, string $triggeredBy = AccountingSyncJob::TRIGGER_EVENT, ?string $userUuid = null): AccountingSyncJob
        {
            throw new RuntimeException('Database gone.');
        }
    });

    expect(accountingWebhook())->toBe([200, ['message' => 'Received.']])
        ->and(World::logged('error'))->toBe(['[Accounting sync] A verified webhook could not be read.']);
});

// -- The schedule ---------------------------------------------------------------------------

test('a provider whose webhooks are set up is pulled on the schedule only when nothing has pulled for a day', function () {
    $never  = World::connection(['company_uuid' => 'c-never']);
    $recent = World::connection(['company_uuid' => 'c-recent', 'last_pulled_at' => now()->subHours(23)]);
    $stale  = World::connection(['company_uuid' => 'c-stale', 'last_pulled_at' => now()->subHours(25)]);

    expect(accountingPullCommand())->toBe('Queued a payment pull for 2 connection(s).')
        ->and(accountingPulls())->toBe([
            $never->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_SCHEDULE],
            $stale->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_SCHEDULE],
        ])
        ->and(array_key_exists($recent->uuid, accountingPulls()))->toBeFalse();
});

test('while its webhooks are not set up, the provider is polled like any other', function () {
    World::$provider->ready = false;
    $recent                 = World::connection(['last_pulled_at' => now()->subMinutes(20)]);

    expect(accountingPullCommand())->toBe('Queued a payment pull for 1 connection(s).')
        ->and(accountingPulls())->toBe([$recent->uuid => [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::TRIGGER_SCHEDULE]]);
});
