<?php

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\Jobs\ProcessAccountingSyncJob;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Support\Carbon;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

/** The uuids of the sync jobs handed to the bus so far. */
function accountingDispatched(): array
{
    return array_map(fn (ProcessAccountingSyncJob $job) => $job->syncJobUuid, World::$bus->of(ProcessAccountingSyncJob::class));
}

test('a request writes a row and nudges a worker on the default queue', function () {
    $connection = World::connection();
    $job        = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1');

    expect($job->only(['company_uuid', 'connection_uuid', 'action', 'local_type', 'local_uuid', 'state', 'attempts', 'triggered_by', 'triggered_by_uuid']))->toBe([
        'company_uuid'      => World::COMPANY,
        'connection_uuid'   => $connection->uuid,
        'action'            => AccountingSyncJob::ACTION_PUSH_INVOICE,
        'local_type'        => AccountingLink::TYPE_INVOICE,
        'local_uuid'        => 'invoice-1',
        'state'             => AccountingSyncJob::STATE_QUEUED,
        'attempts'          => 0,
        'triggered_by'      => AccountingSyncJob::TRIGGER_EVENT,
        'triggered_by_uuid' => null,
    ])
        ->and($job->next_attempt_at->isFuture())->toBeFalse()
        ->and(accountingDispatched())->toBe([$job->uuid])
        // No queue name: the stock worker consumes only the default queue.
        ->and(World::$bus->jobs[0]->queue ?? null)->toBeNull()
        ->and(World::$bus->jobs[0]->tries)->toBe(1);
});

test('a second request for the same record is folded into the open row', function () {
    $connection = World::connection();
    $first      = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1');
    $second     = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1', AccountingSyncJob::TRIGGER_USER, 'user-1');
    $third      = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1');

    expect($second->uuid)->toBe($first->uuid)
        ->and($third->uuid)->toBe($first->uuid)
        ->and(AccountingSyncJob::query()->count())->toBe(1)
        // A person asked once: the row stays theirs when an event asks again.
        ->and($third->triggered_by)->toBe(AccountingSyncJob::TRIGGER_USER)
        ->and($third->triggered_by_uuid)->toBe('user-1');

    // Another action, record or connection is a row of its own.
    World::queue()->enqueue($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1');
    World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-2');
    World::queue()->enqueue(World::connection(['company_uuid' => 'company-2']), AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1');
    expect(AccountingSyncJob::query()->count())->toBe(4);
});

test('a row for a connection that needs reconnecting is held, not dispatched', function () {
    $connection = World::connection(['status' => AccountingConnection::STATUS_NEEDS_RECONNECT]);
    $job        = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1');

    expect($job->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and(accountingDispatched())->toBe([]);

    // Asking again, even by hand, leaves it held.
    $again = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1', AccountingSyncJob::TRIGGER_USER, 'user-1');
    expect($again->uuid)->toBe($job->uuid)
        ->and($again->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and(accountingDispatched())->toBe([]);
});

test('merging respects why a row is waiting', function () {
    $connection = World::connection();
    $enqueue    = fn (string $uuid, string $by = AccountingSyncJob::TRIGGER_EVENT) => World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $uuid, $by, $by === AccountingSyncJob::TRIGGER_USER ? 'user-1' : null);
    $later      = now()->addMinutes(5)->startOfSecond();

    // Backing off after a failure: an event does not hurry it, a person does.
    World::job($connection, ['local_uuid' => 'backing-off', 'next_attempt_at' => $later, 'attempts' => 2, 'error_class' => SyncError::RETRY]);
    expect($enqueue('backing-off')->next_attempt_at->equalTo($later))->toBeTrue()
        ->and(accountingDispatched())->toBe([]);
    $hurried = $enqueue('backing-off', AccountingSyncJob::TRIGGER_USER);
    expect($hurried->next_attempt_at->isFuture())->toBeFalse()
        ->and($hurried->attempts)->toBe(2)
        ->and(accountingDispatched())->toBe([$hurried->uuid]);

    // Put off for another reason (a payment waiting for its invoice): any new request brings it forward.
    World::job($connection, ['local_uuid' => 'put-off', 'next_attempt_at' => $later]);
    expect($enqueue('put-off')->next_attempt_at->isFuture())->toBeFalse();

    // Blocked on a mapping: only a person unblocks it this way.
    $blocked = World::job($connection, ['local_uuid' => 'blocked', 'state' => AccountingSyncJob::STATE_BLOCKED, 'error_class' => SyncError::FIX_MAPPING]);
    expect($enqueue('blocked')->state)->toBe(AccountingSyncJob::STATE_BLOCKED);
    $unblocked = $enqueue('blocked', AccountingSyncJob::TRIGGER_USER);
    expect($unblocked->uuid)->toBe($blocked->uuid)
        ->and($unblocked->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and(accountingDispatched())->toContain($blocked->uuid);

    // Waiting on the provider: it comes back by itself.
    World::job($connection, ['local_uuid' => 'waiting', 'state' => AccountingSyncJob::STATE_WAITING, 'next_attempt_at' => $later]);
    $waiting = $enqueue('waiting', AccountingSyncJob::TRIGGER_USER);
    expect($waiting->state)->toBe(AccountingSyncJob::STATE_WAITING)
        ->and($waiting->next_attempt_at->equalTo($later))->toBeTrue()
        ->and($waiting->triggered_by)->toBe(AccountingSyncJob::TRIGGER_USER)
        ->and(accountingDispatched())->not->toContain($waiting->uuid);
});

test('a failed row goes round again in place; a finished or running one gets a new row', function () {
    $connection = World::connection();
    $failed     = World::job($connection, ['local_uuid' => 'failed', 'state' => AccountingSyncJob::STATE_FAILED, 'attempts' => 8, 'error_class' => SyncError::FIX_RECORD, 'error_code' => 'validation', 'error_message' => 'Bad date', 'started_at' => now(), 'finished_at' => now()]);
    $again      = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'failed', AccountingSyncJob::TRIGGER_BACKFILL, 'user-1');

    expect($again->uuid)->toBe($failed->uuid)
        ->and($again->only(['state', 'attempts', 'error_class', 'error_code', 'error_message', 'started_at', 'finished_at', 'triggered_by', 'triggered_by_uuid']))->toBe([
            'state'        => AccountingSyncJob::STATE_QUEUED, 'attempts' => 0, 'error_class' => null, 'error_code' => null, 'error_message' => null, 'started_at' => null, 'finished_at' => null,
            'triggered_by' => AccountingSyncJob::TRIGGER_BACKFILL, 'triggered_by_uuid' => 'user-1',
        ])
        ->and(accountingDispatched())->toBe([$failed->uuid]);

    foreach ([AccountingSyncJob::STATE_SUCCEEDED, AccountingSyncJob::STATE_SKIPPED, AccountingSyncJob::STATE_CANCELLED, AccountingSyncJob::STATE_RUNNING] as $state) {
        $old = World::job($connection, ['local_uuid' => $state, 'state' => $state]);
        $new = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $state);
        expect($new->uuid)->not->toBe($old->uuid)->and($new->state)->toBe(AccountingSyncJob::STATE_QUEUED);
    }
});

test('a connection has one pull row that is used again and again', function () {
    $connection = World::connection();
    $pull       = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_SCHEDULE);

    foreach ([AccountingSyncJob::STATE_SUCCEEDED, AccountingSyncJob::STATE_SKIPPED, AccountingSyncJob::STATE_CANCELLED, AccountingSyncJob::STATE_FAILED, AccountingSyncJob::STATE_QUEUED] as $state) {
        $pull->forceFill(['state' => $state, 'attempts' => 3, 'finished_at' => now()])->save();
        $next = World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_SCHEDULE);
        expect($next->uuid)->toBe($pull->uuid)->and($next->state)->toBe(AccountingSyncJob::STATE_QUEUED);
    }

    expect(AccountingSyncJob::query()->count())->toBe(1)
        ->and($next->triggered_by)->toBe(AccountingSyncJob::TRIGGER_SCHEDULE);

    // One being worked on is left alone: the next poll gets a row of its own.
    $pull->forceFill(['state' => AccountingSyncJob::STATE_RUNNING])->save();
    World::queue()->enqueue($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_SCHEDULE);
    expect(AccountingSyncJob::query()->count())->toBe(2);
});

test('what is due is what can go now, contacts before invoices before payments', function () {
    $connection = World::connection();
    $payment    = World::job($connection, ['action' => AccountingSyncJob::ACTION_PUSH_PAYMENT, 'local_type' => 'payment']);
    $pull       = World::job($connection, ['action' => AccountingSyncJob::ACTION_PULL_PAYMENTS, 'local_type' => null, 'local_uuid' => null]);
    $invoiceA   = World::job($connection);
    $void       = World::job($connection, ['action' => AccountingSyncJob::ACTION_VOID_INVOICE]);
    $contact    = World::job($connection, ['action' => AccountingSyncJob::ACTION_PUSH_CONTACT, 'local_type' => 'customer', 'state' => AccountingSyncJob::STATE_WAITING, 'next_attempt_at' => null]);
    $invoiceB   = World::job($connection);
    $unknown    = World::job($connection, ['action' => 'something_new']);

    World::job($connection, ['next_attempt_at' => now()->addMinute()]);
    foreach ([AccountingSyncJob::STATE_RUNNING, AccountingSyncJob::STATE_HELD, AccountingSyncJob::STATE_BLOCKED, AccountingSyncJob::STATE_FAILED, AccountingSyncJob::STATE_SUCCEEDED] as $state) {
        World::job($connection, ['state' => $state]);
    }
    World::job(World::connection(['company_uuid' => 'paused', 'status' => AccountingConnection::STATUS_PAUSED]));
    World::job(World::connection(['company_uuid' => 'reconnect', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT]));
    World::job(World::connection(['company_uuid' => 'told-to-wait', 'paused_until' => now()->addMinutes(5)]));
    $resumed = World::job(World::connection(['company_uuid' => 'wait-is-over', 'paused_until' => now()->subMinute()]));

    $due = World::queue()->due();

    expect($due->where('connection_uuid', $connection->uuid)->pluck('uuid')->all())->toBe([$contact->uuid, $invoiceA->uuid, $invoiceB->uuid, $void->uuid, $payment->uuid, $pull->uuid, $unknown->uuid])
        ->and($due)->toHaveCount(8)
        ->and($due->pluck('uuid'))->toContain($resumed->uuid)
        ->and(World::queue()->due(2))->toHaveCount(2);
});

test('the sweep dispatches what is due and takes back rows a dead worker left running', function () {
    $connection = World::connection();
    $due        = World::job($connection);
    $stalled    = World::job($connection, ['state' => AccountingSyncJob::STATE_RUNNING, 'started_at' => now()->subMinutes(SyncQueue::STALLED_AFTER_MINUTES + 1)]);
    $working    = World::job($connection, ['state' => AccountingSyncJob::STATE_RUNNING, 'started_at' => now()->subMinutes(2)]);
    World::job($connection, ['next_attempt_at' => now()->addMinutes(3)]);

    expect(World::queue()->sweep())->toBe(2)
        ->and(accountingDispatched())->toEqualCanonicalizing([$due->uuid, $stalled->uuid])
        ->and($stalled->refresh()->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and($working->refresh()->state)->toBe(AccountingSyncJob::STATE_RUNNING);
});

test('retrying a row starts it over for the person who asked', function () {
    $connection = World::connection();
    $failed     = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED, 'attempts' => 8, 'error_class' => SyncError::RETRY, 'error_message' => 'timeout', 'finished_at' => now()]);
    $blocked    = World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED, 'error_class' => SyncError::FIX_MAPPING]);
    $backingOff = World::job($connection, ['attempts' => 3, 'next_attempt_at' => now()->addHour(), 'error_class' => SyncError::RETRY]);

    foreach ([$failed, $blocked, $backingOff] as $job) {
        $retried = World::queue()->retry($job, 'user-1');
        expect($retried->uuid)->toBe($job->uuid)
            ->and($retried->only(['state', 'attempts', 'error_class', 'error_message', 'finished_at', 'triggered_by', 'triggered_by_uuid']))->toBe([
                'state'        => AccountingSyncJob::STATE_QUEUED, 'attempts' => 0, 'error_class' => null, 'error_message' => null, 'finished_at' => null,
                'triggered_by' => AccountingSyncJob::TRIGGER_USER, 'triggered_by_uuid' => 'user-1',
            ])
            ->and($retried->next_attempt_at->isFuture())->toBeFalse();
    }
    expect(accountingDispatched())->toBe([$failed->uuid, $blocked->uuid, $backingOff->uuid]);
});

test('retrying leaves alone what cannot be hurried, and hurries the open row when there is one', function () {
    $connection = World::connection();
    $running    = World::job($connection, ['state' => AccountingSyncJob::STATE_RUNNING]);
    $held       = World::job($connection, ['state' => AccountingSyncJob::STATE_HELD]);
    $orphan     = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED, 'connection_uuid' => 'gone']);

    expect(World::queue()->retry($running)->state)->toBe(AccountingSyncJob::STATE_RUNNING)
        ->and(World::queue()->retry($held)->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and(World::queue()->retry($orphan)->state)->toBe(AccountingSyncJob::STATE_FAILED)
        ->and(accountingDispatched())->toBe([]);

    // The record was skipped earlier and has since been queued again: that newer row is the one to hurry.
    $skipped = World::job($connection, ['local_uuid' => 'invoice-1', 'state' => AccountingSyncJob::STATE_SKIPPED]);
    $open    = World::job($connection, ['local_uuid' => 'invoice-1', 'next_attempt_at' => now()->addHour(), 'error_class' => SyncError::RETRY]);
    $retried = World::queue()->retry($skipped, 'user-1');
    expect($retried->uuid)->toBe($open->uuid)
        ->and($skipped->refresh()->state)->toBe(AccountingSyncJob::STATE_SKIPPED)
        ->and(accountingDispatched())->toBe([$open->uuid]);

    // On a connection that needs reconnecting a retry is held like anything else.
    $broken = World::connection(['company_uuid' => 'company-2', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT]);
    $failed = World::job($broken, ['state' => AccountingSyncJob::STATE_FAILED]);
    expect(World::queue()->retry($failed)->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and(accountingDispatched())->toBe([$open->uuid]);
});

test('retry failed queues every failed row of the connection', function () {
    $connection = World::connection();
    $a          = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED]);
    $b          = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED]);
    $skipped    = World::job($connection, ['state' => AccountingSyncJob::STATE_SKIPPED]);
    $elsewhere  = World::job(World::connection(['company_uuid' => 'company-2']), ['state' => AccountingSyncJob::STATE_FAILED]);

    expect(World::queue()->retryFailed($connection, 'user-1'))->toBe(2)
        ->and([$a->refresh()->state, $b->refresh()->state, $skipped->refresh()->state, $elsewhere->refresh()->state])->toBe(['queued', 'queued', 'skipped', 'failed'])
        ->and($a->triggered_by_uuid)->toBe('user-1')
        ->and(accountingDispatched())->toBe([$a->uuid, $b->uuid])
        ->and(World::queue()->retryFailed($connection))->toBe(0);
});

test('a backfill covers sent invoices from the date that are not there yet', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection();
    $wanted     = [
        World::invoice(['date' => '2026-03-01'])->uuid,
        World::invoice(['date' => '2026-05-20', 'status' => 'paid'])->uuid,
        World::invoice(['date' => '2026-04-01', 'status' => 'partial'])->uuid,
    ];
    // No date of its own: the day it was created counts.
    $undated = World::invoice(['date' => null, 'created_at' => '2026-03-10 09:00:00'])->uuid;
    // A first push that failed left a link with no id: it still has to go.
    $failedBefore = World::invoice(['date' => '2026-03-05'])->uuid;
    World::link($connection, AccountingLink::TYPE_INVOICE, $failedBefore, ['external_id' => null, 'state' => AccountingLink::STATE_FAILED]);

    World::invoice(['date' => '2026-02-28']);
    World::invoice(['date' => null, 'created_at' => '2026-02-01 09:00:00']);
    World::invoice(['date' => '2026-03-02', 'status' => 'draft']);
    World::invoice(['date' => '2026-03-02', 'status' => 'void']);
    World::invoice(['date' => '2026-03-02', 'status' => 'cancelled']);
    World::invoice(['date' => '2026-03-02', 'customer_uuid' => null]);
    World::invoice(['date' => '2026-03-02', 'company_uuid' => 'company-2']);
    World::link($connection, AccountingLink::TYPE_INVOICE, World::invoice(['date' => '2026-03-03'])->uuid);
    World::link($connection, AccountingLink::TYPE_INVOICE, World::invoice(['date' => '2026-03-04'])->uuid, ['external_id' => null, 'state' => AccountingLink::STATE_SKIPPED]);
    // Linked on another connection only: still to go on this one.
    $elsewhere = World::invoice(['date' => '2026-03-06'])->uuid;
    World::link(World::connection(['company_uuid' => 'company-2']), AccountingLink::TYPE_INVOICE, $elsewhere);

    $expected = [...$wanted, $undated, $failedBefore, $elsewhere];

    expect(World::queue()->backfillCount($connection, '2026-03-01'))->toBe(6)
        ->and(World::queue()->backfillCount($connection, Carbon::parse('2026-03-01 18:30:00')))->toBe(6)
        ->and(World::queue()->backfillCount($connection, '2026-04-01'))->toBe(2)
        ->and(AccountingSyncJob::query()->count())->toBe(0);

    expect(World::queue()->backfill($connection, '2026-03-01', 'user-1'))->toBe(6);
    $jobs = AccountingSyncJob::query()->get();
    expect($jobs->pluck('local_uuid')->all())->toEqualCanonicalizing($expected)
        ->and($jobs->pluck('action')->unique()->all())->toBe([AccountingSyncJob::ACTION_PUSH_INVOICE])
        ->and($jobs->pluck('triggered_by')->unique()->all())->toBe([AccountingSyncJob::TRIGGER_BACKFILL])
        ->and($jobs->pluck('triggered_by_uuid')->unique()->all())->toBe(['user-1'])
        ->and(accountingDispatched())->toHaveCount(6);

    // Running it again queues the same records into the same rows.
    World::queue()->backfill($connection, '2026-03-01');
    expect(AccountingSyncJob::query()->count())->toBe(6);
});

test('a backfill never reaches back before the connection start date', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $connection = World::connection(['settings' => ['start_date' => '2026-04-01']]);
    World::invoice(['date' => '2026-03-15']);
    World::invoice(['date' => '2026-04-01']);
    World::invoice(['date' => '2026-05-01']);

    expect(World::queue()->backfillCount($connection, '2026-01-01'))->toBe(2)
        ->and(World::queue()->backfillCount($connection, '2026-04-15'))->toBe(1);
});

test('sync now queues the right action for the record, as the person who asked', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $voided     = World::invoice(['status' => 'void']);

    $push    = World::queue()->syncNow($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, 'user-1');
    $void    = World::queue()->syncNow($connection, AccountingLink::TYPE_INVOICE, $voided->uuid, 'user-1');
    $payment = World::queue()->syncNow($connection, AccountingLink::TYPE_PAYMENT, 'payment-1');
    $contact = World::queue()->syncNow($connection, AccountingLink::TYPE_CUSTOMER, 'customer-1');

    expect([$push->action, $void->action, $payment->action, $contact->action])->toBe(['push_invoice', 'void_invoice', 'push_payment', 'push_contact'])
        ->and($push->triggered_by)->toBe(AccountingSyncJob::TRIGGER_USER)
        ->and($push->triggered_by_uuid)->toBe('user-1')
        ->and($payment->local_type)->toBe(AccountingLink::TYPE_PAYMENT)
        ->and(fn () => World::queue()->syncNow($connection, 'journal', 'journal-1'))->toThrow(InvalidArgumentException::class, 'Records of type [journal] are not synced.');
});

test('a link a person has to decide about is settled by overwriting, recreating or stopping', function () {
    $connection = World::connection();
    $invoice    = World::invoice();
    $attributes = ['external_id' => 'inv-9', 'external_number' => 'FB-9', 'external_url' => 'https://fakebooks.test/9', 'payload_hash' => 'abc', 'external_updated_at' => now(), 'state' => AccountingLink::STATE_NEEDS_ATTENTION, 'state_reason' => 'Changed there.', 'data' => ['sync_token' => '3']];

    $link = World::queue()->resolve(World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, $attributes), 'overwrite', 'user-1');
    $job  = AccountingSyncJob::query()->first();
    expect($link->only(['state', 'state_reason', 'external_id', 'external_number', 'external_updated_at', 'payload_hash', 'data']))->toBe([
        'state' => AccountingLink::STATE_PENDING, 'state_reason' => null, 'external_id' => 'inv-9', 'external_number' => 'FB-9', 'external_updated_at' => null, 'payload_hash' => null, 'data' => ['sync_token' => '3'],
    ])
        ->and($job->only(['action', 'local_uuid', 'triggered_by', 'triggered_by_uuid']))->toBe(['action' => 'push_invoice', 'local_uuid' => $invoice->uuid, 'triggered_by' => 'user', 'triggered_by_uuid' => 'user-1']);

    $link->forceFill($attributes)->forceFill(['state' => AccountingLink::STATE_DELETED_THERE])->save();
    $link = World::queue()->resolve($link, 'recreate');
    expect($link->refresh()->only(['state', 'external_id', 'external_number', 'external_url', 'data', 'payload_hash']))->toBe([
        'state' => AccountingLink::STATE_PENDING, 'external_id' => null, 'external_number' => null, 'external_url' => null, 'data' => null, 'payload_hash' => null,
    ])
        ->and(AccountingSyncJob::query()->count())->toBe(1);

    $link->forceFill($attributes)->save();
    $link = World::queue()->resolve($link, 'stop');
    expect($link->refresh()->state)->toBe(AccountingLink::STATE_SKIPPED)
        ->and($link->state_reason)->toBe('Syncing was stopped for this record.')
        ->and($link->external_id)->toBe('inv-9')
        ->and(fn () => World::queue()->resolve($link, 'merge'))->toThrow(InvalidArgumentException::class, 'Choose overwrite, stop or recreate.');

    // A link whose connection is gone is settled without queueing anything.
    $orphan = World::link($connection, AccountingLink::TYPE_INVOICE, 'invoice-x', ['connection_uuid' => 'gone', 'state' => AccountingLink::STATE_NEEDS_ATTENTION]);
    expect(World::queue()->resolve($orphan, 'overwrite')->state)->toBe(AccountingLink::STATE_PENDING)
        ->and(AccountingSyncJob::query()->count())->toBe(1);
});

test('rows are held, released and cancelled together when the connection changes state', function () {
    $connection = World::connection();
    $other      = World::job(World::connection(['company_uuid' => 'company-2']));
    $queued     = World::job($connection, ['local_uuid' => 'invoice-1']);
    $blocked    = World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED, 'error_class' => SyncError::FIX_MAPPING, 'error_code' => 'unmapped_sales_account', 'error_message' => 'Choose a sales account']);
    $done       = World::job($connection, ['state' => AccountingSyncJob::STATE_SUCCEEDED]);

    expect(World::queue()->hasOpen($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1'))->toBeTrue()
        ->and(World::queue()->hasOpen($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, 'invoice-1'))->toBeFalse()
        ->and(World::queue()->hasOpen($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $done->local_uuid))->toBeFalse();

    expect(World::queue()->hold($connection))->toBe(1)
        ->and($queued->refresh()->state)->toBe(AccountingSyncJob::STATE_HELD)
        ->and(World::queue()->releaseBlocked($connection))->toBe(1)
        ->and($blocked->refresh()->only(['state', 'error_class', 'error_code', 'error_message']))->toBe(['state' => 'queued', 'error_class' => null, 'error_code' => null, 'error_message' => null])
        ->and(World::queue()->releaseHeld($connection))->toBe(1)
        ->and($queued->refresh()->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and(accountingDispatched())->toBe([$blocked->uuid, $queued->uuid]);

    expect(World::queue()->cancelOpen($connection))->toBe(2)
        ->and([$queued->refresh()->state, $blocked->refresh()->state, $done->refresh()->state, $other->refresh()->state])->toBe(['cancelled', 'cancelled', 'succeeded', 'queued'])
        ->and($queued->finished_at)->not->toBeNull();
});

test('retries back off after 1, 5, 15 and 60 minutes, then every 6 hours', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $minutes = fn (int $attempts) => (int) now()->diffInMinutes(World::queue()->backoff($attempts));

    expect(array_map($minutes, [0, 1, 2, 3, 4, 5, 6, 7]))->toBe([1, 1, 5, 15, 60, 360, 360, 360])
        ->and(SyncQueue::MAX_ATTEMPTS)->toBe(8);
});
