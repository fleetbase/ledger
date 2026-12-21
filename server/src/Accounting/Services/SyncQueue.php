<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\Jobs\ProcessAccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;

/**
 * The accounting sync queue. `ledger_accounting_sync_jobs` is the queue: a row is written first
 * and a Laravel job is only a nudge to look at it, so a lost queue message or a restart loses
 * nothing (the sweep dispatches whatever is due again every minute).
 */
class SyncQueue
{
    /** Minutes to wait after the first, second, third and fourth failed attempt. */
    public const BACKOFF_MINUTES = [1, 5, 15, 60];
    /** Minutes to wait after every attempt from the fifth. */
    public const BACKOFF_THEN_MINUTES = 360;
    /** A job that still fails on this attempt is failed for good. */
    public const MAX_ATTEMPTS = 8;
    /** A row left `running` this long belongs to a worker that died; the sweep queues it again. */
    public const STALLED_AFTER_MINUTES = 15;

    /** States a new request for the same record and action is folded into. */
    protected const MERGEABLE_STATES = [
        AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::STATE_WAITING, AccountingSyncJob::STATE_HELD, AccountingSyncJob::STATE_BLOCKED,
    ];

    /**
     * Ask for a record to be sent (or, for `pull_payments`, for a pull).
     *
     * A second request for the same record and action while one is open is merged into it, and a
     * failed one is queued again in place, so a record never has two rows waiting. The row is
     * then dispatched on the default queue: the stock worker runs `queue:work` with no queue
     * name, so a named queue would never be consumed.
     *
     * @param string      $triggeredBy one of `AccountingSyncJob::TRIGGER_*`
     * @param string|null $userUuid    who asked, when a person did
     */
    public function enqueue(AccountingConnection $connection, string $action, ?string $localType = null, ?string $localUuid = null, string $triggeredBy = AccountingSyncJob::TRIGGER_EVENT, ?string $userUuid = null): AccountingSyncJob
    {
        return $this->place($connection, $action, $localType, $localUuid, $triggeredBy, $userUuid, null);
    }

    /**
     * As `enqueue()`, for a row that is not to run before a given time: a new or finished row is
     * queued for then, and the sweep starts it; a row already waiting keeps its time.
     */
    public function enqueueNotBefore(\DateTimeInterface $notBefore, AccountingConnection $connection, string $action, ?string $localType = null, ?string $localUuid = null, string $triggeredBy = AccountingSyncJob::TRIGGER_EVENT, ?string $userUuid = null): AccountingSyncJob
    {
        return $this->place($connection, $action, $localType, $localUuid, $triggeredBy, $userUuid, $notBefore);
    }

    protected function place(AccountingConnection $connection, string $action, ?string $localType, ?string $localUuid, string $triggeredBy, ?string $userUuid, ?\DateTimeInterface $notBefore): AccountingSyncJob
    {
        $job = $this->reusable($connection, $action, $localType, $localUuid);

        if ($job) {
            $this->merge($job, $connection, $triggeredBy, $userUuid, $notBefore);
        } else {
            $job = AccountingSyncJob::create([
                'company_uuid'      => $connection->company_uuid,
                'connection_uuid'   => $connection->uuid,
                'action'            => $action,
                'local_type'        => $localType,
                'local_uuid'        => $localUuid,
                'state'             => $this->openingState($connection),
                'attempts'          => 0,
                'next_attempt_at'   => $notBefore ?? now(),
                'triggered_by'      => $triggeredBy,
                'triggered_by_uuid' => $userUuid,
            ]);
        }

        if ($this->isDue($job)) {
            $this->dispatch($job);
        }

        return $job;
    }

    /**
     * Rows ready to be worked on now, on connections that can sync, in the order they should go:
     * per connection, contacts before invoices before payments.
     *
     * @return Collection<int, AccountingSyncJob>
     */
    public function due(int $limit = 500): Collection
    {
        $connections = AccountingConnection::query()
            ->select('uuid')
            ->where('status', AccountingConnection::STATUS_CONNECTED)
            ->where(fn (Builder $query) => $query->whereNull('paused_until')->orWhere('paused_until', '<=', now()));

        $order = array_flip(AccountingSyncJob::ACTION_ORDER);

        return AccountingSyncJob::query()
            ->whereIn('connection_uuid', $connections)
            ->whereIn('state', [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::STATE_WAITING])
            ->where(fn (Builder $query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('next_attempt_at')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->sortBy(fn (AccountingSyncJob $job) => [$job->connection_uuid, $order[$job->action] ?? count($order), $job->id])
            ->values();
    }

    /**
     * What the scheduler runs every minute: give rows a dead worker left behind back to the
     * queue, then dispatch everything that is due. Returns how many rows were dispatched.
     */
    public function sweep(): int
    {
        AccountingSyncJob::query()
            ->where('state', AccountingSyncJob::STATE_RUNNING)
            ->where('started_at', '<', now()->subMinutes(static::STALLED_AFTER_MINUTES))
            ->update(['state' => AccountingSyncJob::STATE_QUEUED, 'next_attempt_at' => now()]);

        $due = $this->due();
        $due->each(fn (AccountingSyncJob $job) => $this->dispatch($job));

        return $due->count();
    }

    /**
     * Put the Laravel job that works on a row onto the default queue.
     */
    public function dispatch(AccountingSyncJob $job): void
    {
        Bus::dispatch(new ProcessAccountingSyncJob($job->uuid));
    }

    /**
     * Try a row again now, whatever stopped it, starting its attempts over. A row that is being
     * worked on, or held until the connection is reconnected, is left as it is.
     */
    public function retry(AccountingSyncJob $job, ?string $userUuid = null): AccountingSyncJob
    {
        if (in_array($job->state, [AccountingSyncJob::STATE_RUNNING, AccountingSyncJob::STATE_HELD], true)) {
            return $job;
        }

        $connection = $job->connection;
        if (!$connection) {
            return $job;
        }

        // Another row may already be open for the same record: that one is the one to hurry.
        $open = $job->isOpen() ? null : $this->reusable($connection, $job->action, $job->local_type, $job->local_uuid);
        $job  = $open ?? $job;
        $this->requeue($job, $connection, AccountingSyncJob::TRIGGER_USER, $userUuid);

        if ($this->isDue($job)) {
            $this->dispatch($job);
        }

        return $job;
    }

    /**
     * Try every failed row of a connection again. Returns how many were queued.
     */
    public function retryFailed(AccountingConnection $connection, ?string $userUuid = null): int
    {
        $failed = AccountingSyncJob::query()
            ->where('connection_uuid', $connection->uuid)
            ->where('state', AccountingSyncJob::STATE_FAILED)
            ->orderBy('id')
            ->get();

        $failed->each(fn (AccountingSyncJob $job) => $this->retry($job, $userUuid));

        return $failed->count();
    }

    /**
     * How many invoices a backfill from a date would queue: sent, not void, with a customer,
     * dated on or after it (and the connection's start date), and not already in the provider.
     */
    public function backfillCount(AccountingConnection $connection, \DateTimeInterface|string $since): int
    {
        return $this->backfillQuery($connection, $since)->count();
    }

    /**
     * Queue every invoice a backfill from a date covers. Returns how many were queued.
     */
    public function backfill(AccountingConnection $connection, \DateTimeInterface|string $since, ?string $userUuid = null): int
    {
        $queued = 0;
        $this->backfillQuery($connection, $since)->select('uuid')->orderBy('uuid')->chunk(500, function ($invoices) use ($connection, $userUuid, &$queued) {
            foreach ($invoices as $invoice) {
                $this->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid, AccountingSyncJob::TRIGGER_BACKFILL, $userUuid);
                $queued++;
            }
        });

        return $queued;
    }

    /**
     * Queue one record because a person asked: an invoice (voided there when it is void here and
     * was sent before, otherwise sent or updated), a payment, or a customer.
     *
     * @param string $localType one of `AccountingLink::TYPE_*`
     *
     * @throws \InvalidArgumentException when the type is not one Ledger syncs
     */
    public function syncNow(AccountingConnection $connection, string $localType, string $localUuid, ?string $userUuid = null): AccountingSyncJob
    {
        $action = match ($localType) {
            AccountingLink::TYPE_INVOICE  => $this->isVoidedHere($localUuid) ? AccountingSyncJob::ACTION_VOID_INVOICE : AccountingSyncJob::ACTION_PUSH_INVOICE,
            AccountingLink::TYPE_PAYMENT  => AccountingSyncJob::ACTION_PUSH_PAYMENT,
            AccountingLink::TYPE_CUSTOMER => AccountingSyncJob::ACTION_PUSH_CONTACT,
            default                       => throw new \InvalidArgumentException("Records of type [{$localType}] are not synced."),
        };

        return $this->enqueue($connection, $action, $localType, $localUuid, AccountingSyncJob::TRIGGER_USER, $userUuid);
    }

    /**
     * Settle a link a person has to decide about, then queue the record where that follows:
     *
     *   overwrite  the record was changed there: send Ledger's version over it
     *   recreate   the record was deleted there: send it again as new
     *   stop       leave it alone from now on (until someone overwrites or recreates)
     *
     * @throws \InvalidArgumentException when the action is not one of the three
     */
    public function resolve(AccountingLink $link, string $action, ?string $userUuid = null): AccountingLink
    {
        if ($action === 'stop') {
            $link->forceFill(['state' => AccountingLink::STATE_SKIPPED, 'state_reason' => 'Syncing was stopped for this record.'])->save();

            return $link;
        }

        if (!in_array($action, ['overwrite', 'recreate'], true)) {
            throw new \InvalidArgumentException('Choose overwrite, stop or recreate.');
        }

        // With no updated time to compare against, the provider writes over whatever is there.
        // With no id either, it creates the record afresh.
        $link->forceFill(array_merge(['state' => AccountingLink::STATE_PENDING, 'state_reason' => null, 'external_updated_at' => null, 'payload_hash' => null], $action === 'recreate' ? [
            'external_id'     => null,
            'external_number' => null,
            'external_url'    => null,
            'data'            => null,
        ] : []))->save();

        if ($link->connection) {
            $this->syncNow($link->connection, $link->local_type, $link->local_uuid, $userUuid);
        }

        return $link;
    }

    /**
     * Whether a record already has a row waiting for an action.
     */
    public function hasOpen(AccountingConnection $connection, string $action, ?string $localType, ?string $localUuid): bool
    {
        return $this->matching($connection, $action, $localType, $localUuid)->whereIn('state', AccountingSyncJob::OPEN_STATES)->exists();
    }

    /**
     * Hold a connection's waiting rows until it is reconnected. Returns how many were held.
     */
    public function hold(AccountingConnection $connection): int
    {
        return AccountingSyncJob::query()
            ->where('connection_uuid', $connection->uuid)
            ->whereIn('state', [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::STATE_WAITING, AccountingSyncJob::STATE_RUNNING])
            ->update(['state' => AccountingSyncJob::STATE_HELD]);
    }

    /**
     * Queue a connection's held rows again (it was reconnected). Returns how many.
     */
    public function releaseHeld(AccountingConnection $connection): int
    {
        return $this->release($connection, AccountingSyncJob::STATE_HELD);
    }

    /**
     * Queue a connection's blocked rows again (its mappings were saved). Returns how many.
     */
    public function releaseBlocked(AccountingConnection $connection): int
    {
        return $this->release($connection, AccountingSyncJob::STATE_BLOCKED);
    }

    /**
     * Cancel everything a connection still has open (it was disconnected). Returns how many.
     */
    public function cancelOpen(AccountingConnection $connection): int
    {
        return AccountingSyncJob::query()
            ->where('connection_uuid', $connection->uuid)
            ->whereIn('state', AccountingSyncJob::OPEN_STATES)
            ->update(['state' => AccountingSyncJob::STATE_CANCELLED, 'finished_at' => now()]);
    }

    /**
     * When to try again after a failed attempt: 1, 5, 15 and 60 minutes, then every 6 hours.
     *
     * @param int $attempts how many attempts have failed so far
     */
    public function backoff(int $attempts): Carbon
    {
        return now()->addMinutes(static::BACKOFF_MINUTES[max(1, $attempts) - 1] ?? static::BACKOFF_THEN_MINUTES);
    }

    /**
     * The row a new request for this record and action should reuse: one still waiting, else the
     * failed one. A pull has no record, so its one row per connection is reused every time.
     */
    protected function reusable(AccountingConnection $connection, string $action, ?string $localType, ?string $localUuid): ?AccountingSyncJob
    {
        $states = array_merge(static::MERGEABLE_STATES, [AccountingSyncJob::STATE_FAILED]);
        if ($action === AccountingSyncJob::ACTION_PULL_PAYMENTS) {
            $states = array_merge($states, [AccountingSyncJob::STATE_SUCCEEDED, AccountingSyncJob::STATE_SKIPPED, AccountingSyncJob::STATE_CANCELLED]);
        }

        return $this->matching($connection, $action, $localType, $localUuid)->whereIn('state', $states)->orderByDesc('id')->first();
    }

    protected function matching(AccountingConnection $connection, string $action, ?string $localType, ?string $localUuid): Builder
    {
        return AccountingSyncJob::query()
            ->where('connection_uuid', $connection->uuid)
            ->where('action', $action)
            ->where('local_type', $localType)
            ->where('local_uuid', $localUuid);
    }

    /**
     * Fold a new request into a row that exists.
     */
    protected function merge(AccountingSyncJob $job, AccountingConnection $connection, string $triggeredBy, ?string $userUuid, ?\DateTimeInterface $notBefore = null): void
    {
        $byUser = $triggeredBy === AccountingSyncJob::TRIGGER_USER;

        if (!in_array($job->state, static::MERGEABLE_STATES, true)) {
            // Finished (failed, or an earlier pull): the same row goes round again.
            $this->requeue($job, $connection, $triggeredBy, $userUuid, $notBefore);

            return;
        }

        if ($byUser) {
            // A person asking outranks whatever queued it first: a draft is only sent for a person.
            $job->triggered_by      = $triggeredBy;
            $job->triggered_by_uuid = $userUuid;
        }

        if ($job->state === AccountingSyncJob::STATE_BLOCKED && $byUser) {
            $job->state           = AccountingSyncJob::STATE_QUEUED;
            $job->next_attempt_at = now();
        } elseif ($job->state === AccountingSyncJob::STATE_QUEUED && $notBefore === null && ($byUser || $job->error_class !== SyncError::RETRY)) {
            // Waiting on nothing but its turn (or on another record that has now gone): go now.
            // A row backing off after a failure keeps its time unless a person asked.
            $job->next_attempt_at = now();
        }

        $job->save();
    }

    /**
     * Start a row over: queued, due now, attempts and error cleared.
     */
    protected function requeue(AccountingSyncJob $job, AccountingConnection $connection, string $triggeredBy, ?string $userUuid, ?\DateTimeInterface $notBefore = null): void
    {
        $job->forceFill([
            'state'             => $this->openingState($connection),
            'attempts'          => 0,
            'next_attempt_at'   => $notBefore ?? now(),
            'error_class'       => null,
            'error_code'        => null,
            'error_message'     => null,
            'started_at'        => null,
            'finished_at'       => null,
            'triggered_by'      => $triggeredBy,
            'triggered_by_uuid' => $userUuid,
        ])->save();
    }

    /**
     * A new row waits its turn, unless the connection needs reconnecting: then it is held, and
     * goes when the connection is back.
     */
    protected function openingState(AccountingConnection $connection): string
    {
        return $connection->status === AccountingConnection::STATUS_NEEDS_RECONNECT ? AccountingSyncJob::STATE_HELD : AccountingSyncJob::STATE_QUEUED;
    }

    protected function isDue(AccountingSyncJob $job): bool
    {
        return $job->state === AccountingSyncJob::STATE_QUEUED && ($job->next_attempt_at === null || !$job->next_attempt_at->isFuture());
    }

    protected function release(AccountingConnection $connection, string $state): int
    {
        $jobs = AccountingSyncJob::query()->where('connection_uuid', $connection->uuid)->where('state', $state)->orderBy('id')->get();

        foreach ($jobs as $job) {
            $job->forceFill([
                'state'           => AccountingSyncJob::STATE_QUEUED,
                'next_attempt_at' => now(),
                'error_class'     => null,
                'error_code'      => null,
                'error_message'   => null,
            ])->save();
            $this->dispatch($job);
        }

        return $jobs->count();
    }

    protected function backfillQuery(AccountingConnection $connection, \DateTimeInterface|string $since): Builder
    {
        $since = Carbon::parse($since)->startOfDay();
        $start = $connection->setting('start_date');
        if ($start && Carbon::parse($start)->startOfDay()->gt($since)) {
            $since = Carbon::parse($start)->startOfDay();
        }

        // Already there, or a person stopped syncing it.
        $done = AccountingLink::query()
            ->select('local_uuid')
            ->where('connection_uuid', $connection->uuid)
            ->where('local_type', AccountingLink::TYPE_INVOICE)
            ->where(fn (Builder $query) => $query->whereNotNull('external_id')->orWhere('state', AccountingLink::STATE_SKIPPED));

        return Invoice::query()
            ->setEagerLoads([])
            ->where('company_uuid', $connection->company_uuid)
            ->whereNotIn('status', array_merge(['draft'], InvoiceEvents::VOID_STATUSES))
            ->whereNotNull('customer_uuid')
            ->where(fn (Builder $query) => $query
                ->where('date', '>=', $since->toDateTimeString())
                ->orWhere(fn (Builder $query) => $query->whereNull('date')->where('created_at', '>=', $since->toDateTimeString())))
            ->whereNotIn('uuid', $done);
    }

    protected function isVoidedHere(string $invoiceUuid): bool
    {
        return InvoiceEvents::isVoidStatus(Invoice::query()->setEagerLoads([])->where('uuid', $invoiceUuid)->value('status'));
    }
}
