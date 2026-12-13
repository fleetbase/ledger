<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\Jobs\ProcessAccountingSyncJob;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

/** Queue a job for a record and work on it once. */
function accountingRun(AccountingConnection $connection, string $action, ?string $type = null, ?string $uuid = null, array $attributes = []): AccountingSyncJob
{
    return World::processor()->process(World::job($connection, array_merge(['action' => $action, 'local_type' => $type, 'local_uuid' => $uuid], $attributes)));
}

function accountingPushInvoice(AccountingConnection $connection, Invoice $invoice, array $attributes = []): AccountingSyncJob
{
    return accountingRun($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid, $attributes);
}

function accountingLinkFor(AccountingConnection $connection, string $type, string $uuid): ?AccountingLink
{
    return AccountingLink::query()->where('connection_uuid', $connection->uuid)->where('local_type', $type)->where('local_uuid', $uuid)->first();
}

/** The sync log's lines, as [level, summary]. */
function accountingLogLines(): array
{
    return AccountingSyncLog::query()->orderBy('id')->get()->map(fn (AccountingSyncLog $log) => [$log->level, $log->summary])->all();
}

test('an invoice goes with its customer first, and the links, the row and the log say what happened', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $job        = accountingPushInvoice($connection, $invoice);

    $calls    = World::$provider->calls;
    $contact  = accountingLinkFor($connection, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    $link     = accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    $log      = AccountingSyncLog::query()->first();

    expect(array_column($calls, 'method'))->toBe(['pushContact', 'pushInvoice'])
        ->and($calls[0]['arguments'][1]->uuid)->toBe($invoice->customer_uuid)
        ->and($calls[0]['arguments'][2])->toBeNull()
        ->and($calls[1]['arguments'][1]->uuid)->toBe($invoice->uuid)
        ->and($calls[1]['arguments'][1]->items)->toHaveCount(1)
        ->and($calls[1]['arguments'][2]->uuid)->toBe($contact->uuid)
        ->and($calls[1]['arguments'][3])->toBeNull()
        ->and($contact->only(['external_id', 'external_type', 'state', 'origin']))->toBe(['external_id' => 'contact-1', 'external_type' => 'Contact', 'state' => 'synced', 'origin' => 'local'])
        ->and($link->only(['company_uuid', 'external_id', 'external_type', 'external_number', 'external_url', 'state', 'state_reason', 'origin']))->toBe([
            'company_uuid' => World::COMPANY, 'external_id' => 'invoice-2', 'external_type' => 'Invoice', 'external_number' => 'FB-2', 'external_url' => 'https://fakebooks.test/open/2',
            'state'        => 'synced', 'state_reason' => null, 'origin' => 'local',
        ])
        ->and($link->payload_hash)->toMatch('/^[a-f0-9]{64}$/')
        ->and($link->external_updated_at)->not->toBeNull()
        ->and($link->last_synced_at)->not->toBeNull()
        ->and($job->only(['state', 'attempts', 'next_attempt_at', 'error_class', 'error_message']))->toBe(['state' => 'succeeded', 'attempts' => 1, 'next_attempt_at' => null, 'error_class' => null, 'error_message' => null])
        ->and($job->started_at)->not->toBeNull()
        ->and($job->finished_at)->not->toBeNull()
        ->and($log->only(['sync_job_uuid', 'level', 'summary', 'attempt', 'provider_status', 'correlation_id']))->toBe([
            'sync_job_uuid' => $job->uuid, 'level' => 'info', 'summary' => "Invoice {$invoice->number} sent to Fakebooks.", 'attempt' => 1, 'provider_status' => 200, 'correlation_id' => 'corr-2',
        ])
        ->and($log->duration_ms)->toBeGreaterThanOrEqual(0)
        ->and($connection->refresh()->last_synced_at)->not->toBeNull();
});

test('each provider call has its own idempotency key, steady across retries of the same payload', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::$provider->fail('pushInvoice', new RuntimeException('timeout'));

    $job   = accountingPushInvoice($connection, $invoice);
    $first = World::$provider->calls;
    $job->forceFill(['next_attempt_at' => now()])->save();
    $job    = World::processor()->process($job);
    $second = World::$provider->callsTo('pushInvoice')[1];

    expect($first[0]['key'])->toMatch('/^[a-f0-9]{40}$/')
        ->and($first[1]['key'])->toMatch('/^[a-f0-9]{40}$/')
        ->and($first[0]['key'])->not->toBe($first[1]['key'])
        ->and($first[1]['job'])->toBe($job->uuid)
        ->and($second['key'])->toBe($first[1]['key'])
        // The row remembers the key of the record it is about, not of the contact sent on the way.
        ->and($job->idempotency_key)->toBe($first[1]['key'])
        ->and($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($job->attempts)->toBe(2);

    // The record changes: a different key.
    Invoice::withoutEvents(fn () => $invoice->forceFill(['notes' => 'Leave at the gate'])->save());
    accountingPushInvoice($connection, $invoice);
    expect(World::$provider->callsTo('pushInvoice')[2]['key'])->not->toBe($first[1]['key']);
});

test('an invoice that has not changed is not sent again, and one that has is updated', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    accountingPushInvoice($connection, $invoice);
    $calls  = count(World::$provider->calls);
    $synced = $connection->refresh()->last_synced_at;

    // Status and payments are not part of what is sent.
    Carbon::setTestNow(now()->addMinute());
    Invoice::withoutEvents(fn () => $invoice->forceFill(['status' => 'partial', 'amount_paid' => 400, 'balance' => 600])->save());
    $job = accountingPushInvoice($connection, $invoice);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->calls)->toHaveCount($calls)
        ->and(AccountingSyncLog::query()->count())->toBe(1)
        ->and($connection->refresh()->last_synced_at->equalTo($synced))->toBeTrue();

    Invoice::withoutEvents(fn () => $invoice->forceFill(['due_date' => now()->addDays(14)->toDateString()])->save());
    $before = accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    $job    = accountingPushInvoice($connection, $invoice);
    $update = World::$provider->callsTo('pushInvoice')[1];
    $after  = accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);

    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($update['arguments'][3]->uuid)->toBe($before->uuid)
        // The customer is already there and contact updates are off: it is not sent again.
        ->and(World::$provider->callsTo('pushContact'))->toHaveCount(1)
        ->and($after->external_id)->toBe($before->external_id)
        ->and($after->payload_hash)->not->toBe($before->payload_hash)
        ->and(accountingLogLines()[1])->toBe(['info', "Invoice {$invoice->number} updated in Fakebooks."])
        ->and(AccountingLink::query()->count())->toBe(2);
});

test('an invoice that should not go is skipped with the reason', function (array $invoice, array $setup, string $reason) {
    $connection = World::connection(['settings' => $setup['settings'] ?? []]);
    foreach ($setup['without'] ?? [] as $capability) {
        World::$provider->capabilities[$capability] = false;
    }
    $invoice = World::invoice($invoice);
    if (isset($setup['link'])) {
        World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, $setup['link']);
    }

    $job = accountingPushInvoice($connection, $invoice);

    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($job->error_message)->toBe($reason)
        ->and($job->attempts)->toBe(0)
        ->and($job->finished_at)->not->toBeNull()
        ->and(World::$provider->calls)->toBe([])
        ->and(accountingLogLines())->toBe([['warning', $reason]]);
})->with([
    'void'                    => [['status' => 'void'], [], 'The invoice is void.'],
    'draft'                   => [['status' => 'draft'], [], 'A draft is sent once it is sent in Ledger, or when someone clicks Sync.'],
    'before the start date'   => [['date' => '2026-01-31'], ['settings' => ['start_date' => '2026-02-01']], 'The invoice is dated before the sync start date (2026-02-01).'],
    'created before start'    => [['date' => null, 'created_at' => '2026-01-31 10:00:00'], ['settings' => ['start_date' => '2026-02-01']], 'The invoice is dated before the sync start date (2026-02-01).'],
    'no customer'             => [['customer_uuid' => null], [], 'The invoice has no customer. Add one, then sync it.'],
    'provider takes none'     => [[], ['without' => [Capability::PUSH_INVOICES]], 'Fakebooks does not take invoices.'],
    'provider takes no edits' => [[], ['without' => [Capability::UPDATE_INVOICES], 'link' => []], 'Fakebooks does not take changes to an invoice that was already sent.'],
    'stopped by a person'     => [[], ['link' => ['state' => AccountingLink::STATE_SKIPPED, 'state_reason' => 'Syncing was stopped for this record.']], 'Syncing was stopped for this record.'],
    'stopped, no reason kept' => [[], ['link' => ['state' => AccountingLink::STATE_SKIPPED]], 'Syncing was stopped for this invoice.'],
    'deleted there'           => [[], ['link' => ['state' => AccountingLink::STATE_DELETED_THERE]], 'The invoice was deleted in Fakebooks. Choose Recreate to send it again.'],
]);

test('an invoice that no longer exists, or belongs to another company, is skipped', function () {
    $connection = World::connection();
    $elsewhere  = World::invoice(['company_uuid' => 'company-2']);

    expect(accountingRun($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, 'invoice', 'gone')->error_message)->toBe('The invoice no longer exists.')
        ->and(accountingPushInvoice($connection, $elsewhere)->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and(accountingRun($connection, AccountingSyncJob::ACTION_VOID_INVOICE, 'invoice', 'gone')->error_message)->toBe('The invoice no longer exists.')
        ->and(World::$provider->calls)->toBe([]);
});

test('a draft is sent when a person asks, and an invoice on the start date goes', function () {
    $connection = World::connection(['settings' => ['start_date' => '2026-02-01']]);
    $draft      = World::invoice(['status' => 'draft', 'date' => '2026-02-01']);

    $job = accountingPushInvoice($connection, $draft, ['triggered_by' => AccountingSyncJob::TRIGGER_USER]);

    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushInvoice'))->toHaveCount(1);
});

test('payments an invoice already had are queued once it is there', function () {
    $connection = World::connection();
    $invoice    = World::invoice(['status' => 'partial', 'amount_paid' => 700, 'balance' => 300]);
    $first      = World::payment($invoice, ['amount' => 400, 'created_at' => now()->subHours(2)]);
    $second     = World::payment($invoice, ['amount' => 300, 'created_at' => now()->subHour()]);
    World::payment($invoice, ['payment_method' => 'fakebooks', 'meta' => ['origin' => 'fakebooks']]);
    World::payment($invoice, ['status' => 'failed']);
    World::payment($invoice, ['type' => 'refund']);
    $linked = World::payment($invoice);
    World::link($connection, AccountingLink::TYPE_PAYMENT, $linked->uuid);

    accountingPushInvoice($connection, $invoice, ['triggered_by' => AccountingSyncJob::TRIGGER_BACKFILL, 'triggered_by_uuid' => 'user-1']);

    $payments = AccountingSyncJob::query()->where('action', AccountingSyncJob::ACTION_PUSH_PAYMENT)->orderBy('id')->get();
    expect($payments->pluck('local_uuid')->all())->toBe([$first->uuid, $second->uuid])
        ->and($payments->pluck('triggered_by')->unique()->all())->toBe([AccountingSyncJob::TRIGGER_BACKFILL])
        ->and($payments->first()->triggered_by_uuid)->toBe('user-1')
        ->and(World::$bus->of(ProcessAccountingSyncJob::class))->toHaveCount(2);

    // An update queues none: the payments went when they were recorded.
    Invoice::withoutEvents(fn () => $invoice->forceFill(['notes' => 'changed'])->save());
    World::payment($invoice);
    accountingPushInvoice($connection, $invoice);
    expect(AccountingSyncJob::query()->where('action', AccountingSyncJob::ACTION_PUSH_PAYMENT)->count())->toBe(2);
});

test('payments are not queued behind an invoice when the connection does not send them', function (array $settings, array $without) {
    $connection = World::connection(['settings' => $settings]);
    foreach ($without as $capability) {
        World::$provider->capabilities[$capability] = false;
    }
    $invoice = World::invoice();
    World::payment($invoice);

    expect(accountingPushInvoice($connection, $invoice)->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(AccountingSyncJob::query()->where('action', AccountingSyncJob::ACTION_PUSH_PAYMENT)->count())->toBe(0);
})->with([
    'turned off'          => [['push_payments' => false], []],
    'provider takes none' => [[], [Capability::PUSH_PAYMENTS]],
]);

test('a linked customer is only sent again when contact updates are on and something changed', function () {
    $connection = World::connection(['settings' => ['update_contacts' => true]]);
    $customer   = World::customer();
    accountingPushInvoice($connection, World::invoice(['customer_uuid' => $customer->uuid]));
    expect(World::$provider->callsTo('pushContact'))->toHaveCount(1);

    // Nothing about the customer changed.
    accountingPushInvoice($connection, World::invoice(['customer_uuid' => $customer->uuid]));
    expect(World::$provider->callsTo('pushContact'))->toHaveCount(1);

    World::$capsule->table('customers')->where('uuid', $customer->uuid)->update(['email' => 'accounts@northwind.test', 'updated_at' => now()->addMinute()]);
    accountingPushInvoice($connection, World::invoice(['customer_uuid' => $customer->uuid]));
    $update = World::$provider->callsTo('pushContact')[1];
    expect($update['arguments'][2]->external_id)->toBe('contact-1')
        ->and(AccountingLink::query()->where('local_type', 'customer')->count())->toBe(1);

    // The provider does not take contact updates: the link is used as it is.
    World::$provider->capabilities[Capability::PUSH_CONTACTS] = false;
    World::$capsule->table('customers')->where('uuid', $customer->uuid)->update(['name' => 'Northwind Ltd']);
    accountingPushInvoice($connection, World::invoice(['customer_uuid' => $customer->uuid]));
    expect(World::$provider->callsTo('pushContact'))->toHaveCount(2);
});

test('a customer the provider will not take stops the invoice; a linked one it skips does not', function () {
    $connection = World::connection(['settings' => ['update_contacts' => true]]);
    $customer   = World::customer();
    $invoice    = World::invoice(['customer_uuid' => $customer->uuid]);

    World::$provider->results['pushContact'] = PushResult::skipped('This customer has no name.');
    $job                                     = accountingPushInvoice($connection, $invoice);
    expect($job->state)->toBe(AccountingSyncJob::STATE_FAILED)
        ->and($job->error_class)->toBe(SyncError::FIX_RECORD)
        ->and($job->error_code)->toBe('contact_skipped')
        ->and($job->error_message)->toBe('This customer has no name.')
        ->and(World::$provider->callsTo('pushInvoice'))->toBe([]);

    World::$provider->results['pushContact'] = new PushResult(state: PushResult::SKIPPED);
    expect(accountingPushInvoice($connection, $invoice)->error_message)->toBe('The customer could not be sent to Fakebooks.');

    // Already linked, changed, and the provider skips the update: the invoice still goes.
    World::link($connection, AccountingLink::TYPE_CUSTOMER, $customer->uuid, ['payload_hash' => 'stale']);
    $job = accountingPushInvoice($connection, $invoice);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushInvoice'))->toHaveCount(1);
});

test('what the provider returns decides how the link reads', function () {
    $connection = World::connection();

    // Sent, but something a person should look at.
    $invoice                                 = World::invoice();
    World::$provider->results['pushInvoice'] = new PushResult('inv-1', 'Invoice', state: PushResult::NEEDS_ATTENTION, message: 'Rounded by 1 cent there.', attributes: ['sync_token' => '0']);
    $job                                     = accountingPushInvoice($connection, $invoice);
    $link                                    = accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($link->only(['state', 'state_reason', 'external_id', 'data']))->toBe(['state' => 'needs_attention', 'state_reason' => 'Rounded by 1 cent there.', 'external_id' => 'inv-1', 'data' => ['sync_token' => '0']])
        ->and(accountingLogLines()[0])->toBe(['warning', "Invoice {$invoice->number} sent to Fakebooks. Rounded by 1 cent there."]);

    // An update keeps what the provider did not repeat, and merges what it stored.
    Invoice::withoutEvents(fn () => $invoice->forceFill(['notes' => 'changed'])->save());
    World::$provider->results['pushInvoice'] = new PushResult(attributes: ['etag' => 'b']);
    accountingPushInvoice($connection, $invoice);
    expect($link->refresh()->only(['state', 'state_reason', 'external_id', 'external_type', 'external_updated_at', 'data']))->toBe([
        'state' => 'synced', 'state_reason' => null, 'external_id' => 'inv-1', 'external_type' => 'Invoice', 'external_updated_at' => null, 'data' => ['sync_token' => '0', 'etag' => 'b'],
    ]);

    // Skipped by the provider: the row says why and no link is written.
    $second                                  = World::invoice();
    World::$provider->results['pushInvoice'] = PushResult::skipped('Zero-value invoices are not sent.');
    $job                                     = accountingPushInvoice($connection, $second);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($job->error_message)->toBe('Zero-value invoices are not sent.')
        ->and(accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $second->uuid))->toBeNull();

    // "It worked" without an id cannot be linked, so it is not treated as sent.
    $third                                   = World::invoice();
    World::$provider->results['pushInvoice'] = new PushResult();
    $job                                     = accountingPushInvoice($connection, $third);
    expect($job->state)->toBe(AccountingSyncJob::STATE_FAILED)
        ->and($job->error_code)->toBe('no_external_id')
        ->and($job->error_message)->toBe('Fakebooks did not say which record it created.');
});

test('a row is left alone when it is not its turn', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $unchanged  = fn (array $attributes) => World::processor()->process(World::job($connection, array_merge(['local_uuid' => $invoice->uuid], $attributes)))->state;

    expect($unchanged(['state' => AccountingSyncJob::STATE_SUCCEEDED]))->toBe('succeeded')
        ->and($unchanged(['state' => AccountingSyncJob::STATE_RUNNING]))->toBe('running')
        ->and($unchanged(['state' => AccountingSyncJob::STATE_BLOCKED]))->toBe('blocked')
        ->and($unchanged(['next_attempt_at' => now()->addMinute()]))->toBe('queued');

    // Someone else is working on this connection: the sweep comes back to it.
    Cache::lock('ledger:accounting:connection:' . $connection->uuid, 60)->get();
    expect($unchanged([]))->toBe('queued');

    // Paused by a person, or told by the provider to wait.
    $paused  = World::connection(['company_uuid' => 'paused', 'status' => AccountingConnection::STATUS_PAUSED]);
    $waiting = World::connection(['company_uuid' => 'waiting', 'paused_until' => now()->addMinutes(5)]);
    $pending = World::connection(['company_uuid' => 'pending', 'status' => AccountingConnection::STATUS_PENDING]);
    foreach ([$paused, $waiting, $pending] as $each) {
        expect(World::processor()->process(World::job($each))->state)->toBe('queued');
    }

    expect(World::$provider->calls)->toBe([])
        ->and(AccountingSyncLog::query()->count())->toBe(0);
});

test('a row whose connection cannot take it is closed or held', function () {
    $gone         = World::processor()->process(World::job(World::connection(), ['connection_uuid' => 'gone']));
    $disconnected = World::processor()->process(World::job(World::connection(['company_uuid' => 'c-2', 'status' => AccountingConnection::STATUS_DISCONNECTED])));
    $uninstalled  = World::processor()->process(World::job(World::connection(['company_uuid' => 'c-3', 'provider' => 'otherbooks'])));
    $broken       = World::processor()->process(World::job(World::connection(['company_uuid' => 'c-4', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT]), ['state' => AccountingSyncJob::STATE_WAITING]));

    expect($gone->only(['state', 'error_message']))->toBe(['state' => 'cancelled', 'error_message' => 'The connection was disconnected.'])
        ->and($gone->finished_at)->not->toBeNull()
        ->and($disconnected->state)->toBe(AccountingSyncJob::STATE_CANCELLED)
        ->and($uninstalled->only(['state', 'error_message']))->toBe(['state' => 'failed', 'error_message' => 'The extension for [otherbooks] is not installed.'])
        ->and($broken->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and(World::$provider->calls)->toBe([]);
});

test('the connection is free again after an attempt, however it ended', function () {
    $connection = World::connection();
    World::$provider->fail('pushContact', new Error('a bug in the provider'));

    $job = accountingPushInvoice($connection, World::invoice());

    expect($job->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and($job->error_message)->toBe('a bug in the provider')
        ->and(Cache::lock('ledger:accounting:connection:' . $connection->uuid, 5)->get())->toBeTrue();
});

test('a failure that may pass is retried after 1, 5, 15 and 60 minutes, then 6 hours, and fails for good on the eighth', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    World::subscribe(AccountingSyncNeedsAttention::class);
    $connection = World::connection();
    $invoice    = World::invoice();
    World::link($connection, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    World::$provider->fail('pushInvoice', new RuntimeException('503 Service Unavailable'), 8);
    $job   = World::job($connection, ['local_uuid' => $invoice->uuid]);
    $waits = [];

    for ($attempt = 1; $attempt <= 7; $attempt++) {
        $job = World::processor()->process($job);
        expect($job->only(['state', 'attempts', 'error_class', 'error_message']))->toBe(['state' => 'queued', 'attempts' => $attempt, 'error_class' => 'retry', 'error_message' => '503 Service Unavailable']);
        $waits[] = (int) now()->diffInMinutes($job->next_attempt_at);

        // Not before its time.
        expect(World::processor()->process($job)->attempts)->toBe($attempt);
        Carbon::setTestNow($job->next_attempt_at->copy()->addSecond());
    }

    expect($waits)->toBe([1, 5, 15, 60, 360, 360, 360])
        // A first push that is still being retried shows nothing on the invoice yet.
        ->and(accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid))->toBeNull()
        ->and(World::$notifications->sent)->toBe([]);

    $job  = World::processor()->process($job);
    $link = accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    expect($job->only(['state', 'attempts', 'error_class']))->toBe(['state' => 'failed', 'attempts' => SyncQueue::MAX_ATTEMPTS, 'error_class' => 'retry'])
        ->and($job->finished_at)->not->toBeNull()
        ->and($link->only(['state', 'state_reason', 'external_id']))->toBe(['state' => 'failed', 'state_reason' => '503 Service Unavailable', 'external_id' => null])
        ->and(AccountingSyncLog::query()->orderBy('id')->pluck('level')->all())->toBe(['warning', 'warning', 'warning', 'warning', 'warning', 'warning', 'warning', 'error'])
        ->and(AccountingSyncLog::query()->orderBy('id')->pluck('attempt')->all())->toBe([1, 2, 3, 4, 5, 6, 7, 8])
        ->and(World::$notifications->sent)->toHaveCount(1)
        ->and(World::$notifications->sent[0][1]->context['reason'])->toBe(AccountingSyncNeedsAttention::REASON_FAILING)
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);
});

test('a provider that says wait holds the whole connection back, and it is not an attempt', function () {
    $connection = World::connection();
    $until      = now()->addMinutes(2)->startOfSecond();
    World::$provider->fail('pushContact', new AccountingSyncException(new SyncError(SyncError::WAIT, 'Rate limit reached.', 'rate_limited', $until, 429, '{"error":"slow down"}', 'corr-9')));

    $job   = accountingPushInvoice($connection, World::invoice());
    $other = World::processor()->process(World::job($connection));
    $log   = AccountingSyncLog::query()->first();

    expect($job->only(['state', 'attempts', 'error_class', 'error_code']))->toBe(['state' => 'waiting', 'attempts' => 0, 'error_class' => 'wait', 'error_code' => 'rate_limited'])
        ->and($job->next_attempt_at->equalTo($until))->toBeTrue()
        ->and($connection->refresh()->paused_until->equalTo($until))->toBeTrue()
        ->and($other->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and(World::$provider->calls)->toHaveCount(1)
        ->and($log->only(['level', 'summary', 'provider_status', 'provider_body', 'correlation_id']))->toBe([
            'level' => 'warning', 'summary' => 'Rate limit reached.', 'provider_status' => 429, 'provider_body' => '{"error":"slow down"}', 'correlation_id' => 'corr-9',
        ])
        ->and(AccountingLink::query()->count())->toBe(0);

    // When the time has come it goes.
    Carbon::setTestNow($until->copy()->addSecond());
    expect(World::queue()->due()->pluck('uuid')->all())->toContain($job->uuid)
        ->and(World::processor()->process($job)->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED);
});

test('tokens the provider no longer accepts hold everything until the connection is back', function () {
    World::subscribe(AccountingSyncNeedsAttention::class);
    $connection = World::connection();
    $other      = World::job($connection);
    World::$provider->fail('pushContact', AccountingSyncException::reauthorise('The connection was revoked in Fakebooks.', 'revoked'));

    $job = accountingPushInvoice($connection, World::invoice());

    expect($job->only(['state', 'attempts', 'error_class', 'error_code']))->toBe(['state' => 'held', 'attempts' => 0, 'error_class' => 'reauthorise', 'error_code' => 'revoked'])
        ->and($other->refresh()->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT)
        ->and($connection->last_error)->toBe('The connection was revoked in Fakebooks.')
        ->and(World::$notifications->sent)->toHaveCount(1)
        ->and(World::$notifications->sent[0][1]->context['reason'])->toBe(AccountingSyncNeedsAttention::REASON_RECONNECT)
        ->and(AccountingLink::query()->count())->toBe(0);
});

test('a connection with no tokens, or tokens that cannot be renewed, is caught before the provider is called', function () {
    $connection = World::connection([], null, false);
    $job        = accountingPushInvoice($connection, World::invoice());
    expect($job->only(['state', 'error_class', 'error_code']))->toBe(['state' => 'held', 'error_class' => 'reauthorise', 'error_code' => 'no_tokens'])
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT);

    // A stale token is renewed first, and the push uses the new one.
    $stale = World::connection(['company_uuid' => 'c-2'], new TokenSet('old', 'r-old', now()->subMinute()));
    $job   = World::processor()->process(World::job($stale, ['local_uuid' => World::invoice(['company_uuid' => 'c-2'])->uuid]));
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(array_column(World::$provider->calls, 'method'))->toBe(['refresh', 'pushContact', 'pushInvoice'])
        ->and(World::$provider->callsTo('pushInvoice')[0]['arguments'][0]->credential->access_token)->toBe('access-2');
});

test('a missing mapping blocks the record until mappings are saved', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::$provider->fail('pushInvoice', AccountingSyncException::fixMapping('Map tax 7.5%', 'unmapped_tax_rate'));

    $job  = accountingPushInvoice($connection, $invoice);
    $link = accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    expect($job->only(['state', 'attempts', 'error_class', 'error_code', 'error_message']))->toBe(['state' => 'blocked', 'attempts' => 0, 'error_class' => 'fix_mapping', 'error_code' => 'unmapped_tax_rate', 'error_message' => 'Map tax 7.5%'])
        ->and($job->finished_at)->toBeNull()
        ->and($link->only(['state', 'state_reason', 'external_id']))->toBe(['state' => 'failed', 'state_reason' => 'Map tax 7.5%', 'external_id' => null])
        ->and(accountingLogLines())->toBe([['warning', 'Map tax 7.5%']])
        ->and(World::processor()->process($job)->state)->toBe(AccountingSyncJob::STATE_BLOCKED);

    // Saving mappings lets it go, and the link that said "failed" now says "synced".
    World::mappings()->save($connection, []);
    $job = World::processor()->process($job->refresh());
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($link->refresh()->only(['state', 'state_reason']))->toBe(['state' => 'synced', 'state_reason' => null])
        ->and($link->external_id)->not->toBeNull()
        ->and(AccountingLink::query()->where('local_type', 'invoice')->count())->toBe(1);
});

test('a record the provider rejects fails with its message, and one it will never take is skipped', function () {
    World::subscribe(AccountingSyncNeedsAttention::class);
    $connection                  = World::connection();
    $invoice                     = World::invoice();
    $body                        = str_repeat('x', AccountingSyncLog::BODY_LIMIT + 500);
    World::$provider->classifier = fn (Throwable $e) => new SyncError(SyncError::FIX_RECORD, 'The due date is before the invoice date.', 'validation', null, 400, $body, 'corr-7');
    World::$provider->fail('pushInvoice', new RuntimeException('HTTP 400'));

    $job = accountingPushInvoice($connection, $invoice);
    $log = AccountingSyncLog::query()->first();
    expect($job->only(['state', 'attempts', 'error_class', 'error_code', 'error_message']))->toBe(['state' => 'failed', 'attempts' => 1, 'error_class' => 'fix_record', 'error_code' => 'validation', 'error_message' => 'The due date is before the invoice date.'])
        ->and($log->level)->toBe('error')
        ->and(strlen($log->provider_body))->toBe(AccountingSyncLog::BODY_LIMIT)
        ->and($log->provider_status)->toBe(400)
        ->and(accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid)->state)->toBe(AccountingLink::STATE_FAILED)
        ->and(World::$notifications->sent)->toHaveCount(1);

    $second = World::invoice();
    World::$provider->fail('pushInvoice', AccountingSyncException::giveUp('Fakebooks sync does not support invoices in this currency.', 'unsupported'));
    $job = accountingPushInvoice($connection, $second);
    expect($job->only(['state', 'attempts', 'error_class', 'error_message']))->toBe(['state' => 'skipped', 'attempts' => 1, 'error_class' => 'give_up', 'error_message' => 'Fakebooks sync does not support invoices in this currency.'])
        ->and($job->finished_at)->not->toBeNull()
        ->and(accountingLinkFor($connection, AccountingLink::TYPE_INVOICE, $second->uuid))->toBeNull()
        // Skipped is not failing: nobody is notified again.
        ->and(World::$notifications->sent)->toHaveCount(1);
});

test('a record changed, deleted or locked there is put in front of a person, not overwritten', function (string $code, string $class, string $jobState, string $linkState) {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::link($connection, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    $link = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['external_updated_at' => now()->subDay(), 'payload_hash' => 'older']);
    World::$provider->fail('pushInvoice', new AccountingSyncException(new SyncError($class, 'Edited in Fakebooks since it was sent.', $code)));

    $job = accountingPushInvoice($connection, $invoice);

    expect($job->state)->toBe($jobState)
        ->and($job->error_code)->toBe($code)
        ->and($link->refresh()->only(['state', 'state_reason', 'payload_hash']))->toBe(['state' => $linkState, 'state_reason' => 'Edited in Fakebooks since it was sent.', 'payload_hash' => 'older'])
        ->and($link->external_id)->not->toBeNull();
})->with([
    'changed there'       => [SyncError::CODE_CHANGED_THERE, SyncError::FIX_RECORD, 'failed', AccountingLink::STATE_NEEDS_ATTENTION],
    'deleted there'       => [SyncError::CODE_DELETED_THERE, SyncError::FIX_RECORD, 'failed', AccountingLink::STATE_DELETED_THERE],
    'locked there'        => [SyncError::CODE_LOCKED_THERE, SyncError::GIVE_UP, 'skipped', AccountingLink::STATE_OUT_OF_SYNC],
    'rejected for itself' => ['validation', SyncError::FIX_RECORD, 'failed', AccountingLink::STATE_FAILED],
]);

test('a passing failure leaves a synced link as it is, and overwriting after a conflict sends it again', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::link($connection, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    $link = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['external_updated_at' => now()->subDay(), 'payload_hash' => 'older']);

    World::$provider->fail('pushInvoice', new RuntimeException('timeout'));
    accountingPushInvoice($connection, $invoice);
    expect($link->refresh()->state)->toBe(AccountingLink::STATE_SYNCED);

    World::$provider->fail('pushInvoice', AccountingSyncException::fixRecord('Edited in Fakebooks since it was sent.', SyncError::CODE_CHANGED_THERE));
    accountingPushInvoice($connection, $invoice, ['local_uuid' => $invoice->uuid]);
    expect($link->refresh()->state)->toBe(AccountingLink::STATE_NEEDS_ATTENTION);

    // The person chooses to overwrite: the provider gets the link with no updated time to compare.
    World::queue()->resolve($link, 'overwrite', 'user-1');
    $compared                                = 'not called';
    World::$provider->results['pushInvoice'] = function ($connection, $invoice, $contact, $link) use (&$compared) {
        $compared = $link->external_updated_at;
    };
    $job = World::processor()->process(AccountingSyncJob::query()->where('state', 'queued')->where('triggered_by', 'user')->first());
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($compared)->toBeNull()
        ->and($link->refresh()->state)->toBe(AccountingLink::STATE_SYNCED);
});

test('a void here voids the invoice there', function () {
    $connection = World::connection();
    $invoice    = World::invoice(['status' => 'void']);
    $link       = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['payload_hash' => 'sent-hash']);

    $job  = accountingRun($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    $call = World::$provider->callsTo('voidInvoice')[0];

    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($call['arguments'][2]->uuid)->toBe($link->uuid)
        ->and($call['key'])->toMatch('/^[a-f0-9]{40}$/')
        ->and($link->refresh()->only(['state', 'payload_hash']))->toBe(['state' => 'voided', 'payload_hash' => 'sent-hash'])
        ->and($link->existsThere())->toBeFalse()
        ->and(accountingLogLines())->toBe([['info', "Invoice {$invoice->number} voided in Fakebooks."]]);

    // Asked again: it already is.
    $again = accountingRun($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    expect($again->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('voidInvoice'))->toHaveCount(1);
});

test('a void that has nothing to void there is skipped with the reason', function (array $invoice, ?array $link, array $without, string $reason) {
    $connection = World::connection();
    foreach ($without as $capability) {
        World::$provider->capabilities[$capability] = false;
    }
    $invoice = World::invoice($invoice);
    if ($link !== null) {
        World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, $link);
    }

    $job = accountingRun($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);

    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($job->error_message)->toBe($reason)
        ->and(World::$provider->calls)->toBe([]);
})->with([
    'not void here'        => [['status' => 'sent'], [], [], 'The invoice is not void in Ledger.'],
    'never sent'           => [['status' => 'void'], null, [], 'The invoice was never sent to Fakebooks.'],
    'first push failed'    => [['status' => 'void'], ['external_id' => null, 'state' => 'failed'], [], 'The invoice was never sent to Fakebooks.'],
    'deleted there'        => [['status' => 'cancelled'], ['state' => 'deleted_there'], [], 'The invoice was already deleted in Fakebooks.'],
    'provider cannot void' => [['status' => 'void'], [], [Capability::VOID_INVOICES], 'Fakebooks does not take voids from Ledger. Void the invoice there by hand.'],
]);

test('a void the provider answers in its own way is recorded as it answered', function () {
    $connection = World::connection();
    $invoice    = World::invoice(['status' => 'void']);
    $link       = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);

    World::$provider->results['voidInvoice'] = PushResult::skipped('Paid invoices cannot be voided there.');
    $job                                     = accountingRun($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($job->error_message)->toBe('Paid invoices cannot be voided there.')
        ->and($link->refresh()->state)->toBe(AccountingLink::STATE_SYNCED);

    World::$provider->results['voidInvoice'] = new PushResult(state: PushResult::NEEDS_ATTENTION, message: 'Voided, but its payment was left unallocated.');
    $job                                     = accountingRun($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($link->refresh()->only(['state', 'state_reason']))->toBe(['state' => 'needs_attention', 'state_reason' => 'Voided, but its payment was left unallocated.']);
});

test('a payment goes to the invoice that is already there', function () {
    $connection  = World::connection();
    $invoice     = World::invoice();
    $invoiceLink = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    $payment     = World::payment($invoice);

    $job  = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $payment->uuid);
    $call = World::$provider->callsTo('pushPayment')[0];
    $link = accountingLinkFor($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid);

    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and($call['arguments'][1]->uuid)->toBe($payment->uuid)
        ->and($call['arguments'][2]->uuid)->toBe($invoice->uuid)
        ->and($call['arguments'][3]->uuid)->toBe($invoiceLink->uuid)
        ->and($job->idempotency_key)->toBe($call['key'])
        ->and($link->only(['external_id', 'external_type', 'state', 'origin']))->toBe(['external_id' => 'payment-1', 'external_type' => 'Payment', 'state' => 'synced', 'origin' => 'local'])
        ->and(accountingLogLines())->toBe([['info', "Payment on invoice {$invoice->number} sent to Fakebooks."]]);

    // Asked again: it is there, and is not sent twice.
    $again = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $payment->uuid);
    expect($again->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushPayment'))->toHaveCount(1);

    $second                                  = World::payment($invoice);
    World::$provider->results['pushPayment'] = PushResult::skipped('Payments in a closed period are not taken.');
    $job                                     = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $second->uuid);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and(accountingLinkFor($connection, AccountingLink::TYPE_PAYMENT, $second->uuid))->toBeNull();
});

test('a payment that should not go is skipped with the reason', function (array $payment, array $setup, string $reason) {
    $connection = World::connection(['settings' => $setup['settings'] ?? []]);
    foreach ($setup['without'] ?? [] as $capability) {
        World::$provider->capabilities[$capability] = false;
    }
    $invoice = World::invoice();
    if ($setup['invoice_linked'] ?? true) {
        World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    }
    $payment = World::payment($invoice, $payment);
    if (isset($setup['link'])) {
        World::link($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid, $setup['link']);
    }

    $job = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $payment->uuid);

    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($job->error_message)->toBe(str_replace('{number}', $invoice->number, $reason))
        ->and(World::$provider->calls)->toBe([]);
})->with([
    'not for an invoice'    => [['subject_uuid' => null], [], 'The payment is not for an invoice.'],
    'its invoice is gone'   => [['subject_uuid' => 'gone'], [], 'The payment is not for an invoice.'],
    'payments turned off'   => [[], ['settings' => ['push_payments' => false]], 'Sending payments to Fakebooks is turned off.'],
    'provider takes none'   => [[], ['without' => [Capability::PUSH_PAYMENTS]], 'Fakebooks does not take payments.'],
    'recorded there'        => [['meta' => ['origin' => 'fakebooks']], [], 'The payment was recorded in Fakebooks, so it is not sent back.'],
    'linked from there'     => [[], ['link' => ['origin' => AccountingLink::ORIGIN_PROVIDER]], 'The payment was recorded in Fakebooks, so it is not sent back.'],
    'no amount'             => [['amount' => 0], [], 'The payment has no amount.'],
    'invoice was not sent'  => [[], ['invoice_linked' => false], 'Invoice {number} is not in Fakebooks, so its payment was not sent.'],
]);

test('a payment that no longer exists is skipped', function () {
    $job = accountingRun(World::connection(), AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, 'gone');

    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)->and($job->error_message)->toBe('The payment no longer exists.');
});

test('a payment waits for its invoice when the invoice is on its way', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $payment    = World::payment($invoice);
    $invoiceJob = World::job($connection, ['local_uuid' => $invoice->uuid]);

    $job = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $payment->uuid);
    expect($job->only(['state', 'attempts', 'error_message', 'started_at']))->toBe(['state' => 'queued', 'attempts' => 0, 'error_message' => null, 'started_at' => null])
        ->and((int) round(now()->diffInMinutes($job->next_attempt_at)))->toBe(10)
        ->and(World::$provider->calls)->toBe([])
        ->and(AccountingSyncLog::query()->count())->toBe(0);

    // The invoice goes, which queues its payments: the waiting row is brought forward, not doubled.
    World::processor()->process($invoiceJob);
    expect($job->refresh()->next_attempt_at->isFuture())->toBeFalse()
        ->and(AccountingSyncJob::query()->where('action', AccountingSyncJob::ACTION_PUSH_PAYMENT)->count())->toBe(1)
        ->and(World::processor()->process($job)->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushPayment'))->toHaveCount(1);
});

test('a customer can be sent by itself', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::invoice(['customer_uuid' => $invoice->customer_uuid, 'company_uuid' => 'company-2']);

    $job = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_CONTACT, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushContact'))->toHaveCount(1)
        ->and(accountingLinkFor($connection, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid)->external_id)->toBe('contact-1')
        ->and(accountingLogLines())->toBe([['info', 'Northwind is linked to a contact in Fakebooks.']]);

    // Already linked: nothing is sent and nothing more is logged.
    $again = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_CONTACT, AccountingLink::TYPE_CUSTOMER, $invoice->customer_uuid);
    expect($again->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushContact'))->toHaveCount(1)
        ->and(AccountingSyncLog::query()->count())->toBe(1);

    $unknown = accountingRun($connection, AccountingSyncJob::ACTION_PUSH_CONTACT, AccountingLink::TYPE_CUSTOMER, 'nobody');
    expect($unknown->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($unknown->error_message)->toBe('The customer has no invoice in Ledger.');
});

test('a pull runs through the queue, quietly when it finds nothing', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['external_id' => 'inv-1']);

    $job = accountingRun($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pullPayments'))->toHaveCount(1)
        ->and(AccountingSyncLog::query()->count())->toBe(0)
        ->and($connection->refresh()->last_synced_at)->toBeNull()
        ->and($connection->last_pulled_at)->not->toBeNull();

    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 400, 'USD', now())];
    $job                       = accountingRun($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS);
    expect($job->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(accountingLogLines())->toBe([['info', '1 payment(s) recorded from Fakebooks.']])
        ->and($invoice->refresh()->amount_paid)->toBe(400);

    // The provider call itself failing is classified like any other.
    World::$provider->fail('pullPayments', new RuntimeException('timeout'));
    $job = accountingRun($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS);
    expect($job->only(['state', 'attempts', 'error_class']))->toBe(['state' => 'queued', 'attempts' => 1, 'error_class' => 'retry'])
        ->and(AccountingLink::query()->where('local_type', 'invoice')->count())->toBe(1);
});

test('an action Ledger does not know is skipped, not retried', function () {
    $job = accountingRun(World::connection(), 'push_credit_note', 'credit_note', 'cn-1');

    expect($job->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and($job->error_message)->toBe('Ledger does not know the action [push_credit_note].');
});

test('the queued job works on its row, and does nothing when the row is gone', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $job        = World::job($connection, ['local_uuid' => $invoice->uuid]);

    (new ProcessAccountingSyncJob($job->uuid))->handle(World::processor());
    (new ProcessAccountingSyncJob('no-such-row'))->handle(World::processor());

    expect($job->refresh()->state)->toBe(AccountingSyncJob::STATE_SUCCEEDED)
        ->and(World::$provider->callsTo('pushInvoice'))->toHaveCount(1);
});
