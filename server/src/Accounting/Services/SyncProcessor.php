<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Works on one row of the accounting sync queue: decides whether the record should go, calls the
 * provider, writes the link and the log line, and does what the kind of failure calls for.
 *
 * One connection is worked on at a time, under a cache lock, so an invoice never races its own
 * contact or payment, and a provider's rate limit is met by one caller.
 */
class SyncProcessor
{
    /** The longest one attempt may hold a connection before the lock lets someone else in. */
    protected const LOCK_SECONDS = 300;

    /** How long a payment waits for its invoice to be sent before it looks again. */
    protected const WAIT_FOR_INVOICE_MINUTES = 10;

    public function __construct(
        protected AccountingProviderRegistry $providers,
        protected ConnectionManager $connections,
        protected SyncQueue $queue,
        protected PaymentPuller $puller,
    ) {
    }

    /**
     * Work on a row if it is due and its connection is free and able to sync. A row that cannot
     * go now is left as it is: the sweep comes back to it.
     */
    public function process(AccountingSyncJob $job): AccountingSyncJob
    {
        if (!in_array($job->state, [AccountingSyncJob::STATE_QUEUED, AccountingSyncJob::STATE_WAITING], true) || ($job->next_attempt_at && $job->next_attempt_at->isFuture())) {
            return $job;
        }

        $connection = $job->connection;
        if (!$connection || $connection->status === AccountingConnection::STATUS_DISCONNECTED) {
            return $this->close($job, AccountingSyncJob::STATE_CANCELLED, 'The connection was disconnected.');
        }
        if (!$this->providers->has($connection->provider)) {
            return $this->close($job, AccountingSyncJob::STATE_FAILED, "The extension for [{$connection->provider}] is not installed.");
        }
        if ($connection->status === AccountingConnection::STATUS_NEEDS_RECONNECT) {
            $job->forceFill(['state' => AccountingSyncJob::STATE_HELD])->save();

            return $job;
        }
        if (!$connection->canSync()) {
            // Paused, waiting for the user to pick an organisation, or told by the provider to wait.
            return $job;
        }

        $lock = Cache::lock('ledger:accounting:connection:' . $connection->uuid, static::LOCK_SECONDS);
        if (!$lock->get()) {
            return $job;
        }

        try {
            return $this->attempt($job, $connection, $this->providers->get($connection->provider));
        } finally {
            $lock->release();
        }
    }

    protected function attempt(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider): AccountingSyncJob
    {
        $started = microtime(true);
        $job->forceFill(['state' => AccountingSyncJob::STATE_RUNNING, 'started_at' => now(), 'finished_at' => null])->save();

        try {
            $this->connections->freshCredential($connection);

            $outcome = match ($job->action) {
                AccountingSyncJob::ACTION_PUSH_INVOICE  => $this->pushInvoice($job, $connection, $provider),
                AccountingSyncJob::ACTION_VOID_INVOICE  => $this->voidInvoice($job, $connection, $provider),
                AccountingSyncJob::ACTION_PUSH_PAYMENT  => $this->pushPayment($job, $connection, $provider),
                AccountingSyncJob::ACTION_PUSH_CONTACT  => $this->pushContact($job, $connection, $provider),
                AccountingSyncJob::ACTION_PULL_PAYMENTS => $this->pullPayments($connection, $provider),
                default                                 => SyncOutcome::skipped("Ledger does not know the action [{$job->action}]."),
            };
        } catch (\Throwable $e) {
            return $this->fail($job, $connection, $e, $started);
        }

        return $this->finish($job, $connection, $outcome, $started);
    }

    // -- Actions ----------------------------------------------------------------------------

    protected function pushInvoice(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider): SyncOutcome
    {
        $label   = $provider->label();
        $invoice = $this->invoice($connection, $job->local_uuid);
        if (!$invoice) {
            return SyncOutcome::skipped('The invoice no longer exists.');
        }

        $link = $this->link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
        if ($link?->state === AccountingLink::STATE_SKIPPED) {
            return SyncOutcome::skipped($link->state_reason ?: 'Syncing was stopped for this invoice.');
        }
        if ($link?->state === AccountingLink::STATE_DELETED_THERE) {
            return SyncOutcome::skipped("The invoice was deleted in {$label}. Choose Recreate to send it again.");
        }
        if (InvoiceEvents::isVoidStatus($invoice->status)) {
            return SyncOutcome::skipped('The invoice is void.');
        }
        if ($invoice->status === 'draft' && $job->triggered_by !== AccountingSyncJob::TRIGGER_USER) {
            return SyncOutcome::skipped('A draft is sent once it is sent in Ledger, or when someone clicks Sync.');
        }

        $start = $connection->setting('start_date');
        $date  = $invoice->date ?? $invoice->created_at;
        if ($start && $date && $date->lt(Carbon::parse($start)->startOfDay())) {
            return SyncOutcome::skipped("The invoice is dated before the sync start date ({$start}).");
        }

        $customer = $invoice->customer;
        if (!$customer) {
            return SyncOutcome::skipped('The invoice has no customer. Add one, then sync it.');
        }
        if (!$this->can($provider, Capability::PUSH_INVOICES)) {
            return SyncOutcome::skipped("{$label} does not take invoices.");
        }

        $exists = (bool) $link?->existsThere();
        if ($exists && !$this->can($provider, Capability::UPDATE_INVOICES)) {
            return SyncOutcome::skipped("{$label} does not take changes to an invoice that was already sent.");
        }

        // Unchanged since the last time it went: nothing to send, and no call is spent on it.
        $hash = $this->invoiceHash($invoice);
        if ($exists && $link->payload_hash === $hash && in_array($link->state, [AccountingLink::STATE_SYNCED, AccountingLink::STATE_NEEDS_ATTENTION], true)) {
            // Invoices are saved far more often than they change: no log line for a save that sends nothing.
            return SyncOutcome::succeeded("Invoice {$invoice->number} has not changed since it was last sent to {$label}.", null, true);
        }

        $contact = $this->ensureContact($job, $connection, $provider, $customer);
        $result  = $this->call($job, 'invoice:' . $hash, fn () => $provider->pushInvoice($connection, $invoice, $contact, $exists ? $link : null));
        if ($result->state !== PushResult::SKIPPED) {
            $this->writeLink($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, $result, $hash, $link, $label);

            if (!$exists) {
                // Payments recorded before the invoice got there (a backfill, a part-paid invoice
                // synced by hand) have had no chance to go yet.
                $this->queuePayments($job, $connection, $provider, $invoice);
            }
        }

        return SyncOutcome::fromResult($result, $exists ? "Invoice {$invoice->number} updated in {$label}." : "Invoice {$invoice->number} sent to {$label}.");
    }

    protected function voidInvoice(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider): SyncOutcome
    {
        $label   = $provider->label();
        $invoice = $this->invoice($connection, $job->local_uuid);
        if (!$invoice) {
            return SyncOutcome::skipped('The invoice no longer exists.');
        }
        if (!InvoiceEvents::isVoidStatus($invoice->status)) {
            return SyncOutcome::skipped('The invoice is not void in Ledger.');
        }

        $link = $this->link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
        if (!$link || empty($link->external_id)) {
            return SyncOutcome::skipped("The invoice was never sent to {$label}.");
        }
        if ($link->state === AccountingLink::STATE_VOIDED) {
            return SyncOutcome::succeeded("Invoice {$invoice->number} is already void in {$label}.");
        }
        if ($link->state === AccountingLink::STATE_DELETED_THERE) {
            return SyncOutcome::skipped("The invoice was already deleted in {$label}.");
        }
        if (!$this->can($provider, Capability::VOID_INVOICES)) {
            return SyncOutcome::skipped("{$label} does not take voids from Ledger. Void the invoice there by hand.");
        }

        $result = $this->call($job, 'void:' . $link->external_id, fn () => $provider->voidInvoice($connection, $invoice, $link));
        if ($result->state !== PushResult::SKIPPED) {
            $result->state = $result->state === PushResult::SYNCED ? PushResult::VOIDED : $result->state;
            $this->writeLink($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, $result, $link->payload_hash, $link, $label);
        }

        return SyncOutcome::fromResult($result, "Invoice {$invoice->number} voided in {$label}.");
    }

    protected function pushPayment(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider): SyncOutcome
    {
        $label   = $provider->label();
        $payment = Transaction::query()->where('uuid', $job->local_uuid)->where('company_uuid', $connection->company_uuid)->first();
        if (!$payment) {
            return SyncOutcome::skipped('The payment no longer exists.');
        }

        $invoice = $payment->subject_uuid ? $this->invoice($connection, $payment->subject_uuid) : null;
        if (!$invoice) {
            return SyncOutcome::skipped('The payment is not for an invoice.');
        }
        if (!$connection->setting('push_payments')) {
            return SyncOutcome::skipped("Sending payments to {$label} is turned off.");
        }
        if (!$this->can($provider, Capability::PUSH_PAYMENTS)) {
            return SyncOutcome::skipped("{$label} does not take payments.");
        }

        // A payment that was recorded there is never sent back, however it got here.
        $link = $this->link($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid);
        if (data_get($payment->meta, 'origin') === $connection->provider || $link?->origin === AccountingLink::ORIGIN_PROVIDER) {
            return SyncOutcome::skipped("The payment was recorded in {$label}, so it is not sent back.");
        }
        if ($link?->existsThere()) {
            return SyncOutcome::succeeded("The payment on invoice {$invoice->number} is already in {$label}.");
        }
        if ((int) $payment->amount <= 0) {
            return SyncOutcome::skipped('The payment has no amount.');
        }

        $invoiceLink = $this->link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
        if (!$invoiceLink?->existsThere()) {
            if ($this->queue->hasOpen($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid)) {
                // The invoice's own row brings this one forward the moment it has gone.
                return SyncOutcome::later('Waiting for its invoice to be sent first.', now()->addMinutes(static::WAIT_FOR_INVOICE_MINUTES));
            }

            return SyncOutcome::skipped("Invoice {$invoice->number} is not in {$label}, so its payment was not sent.");
        }

        $hash   = hash('sha256', json_encode([(int) $payment->amount, $payment->currency, (string) $payment->settled_at, $payment->payment_method, $payment->reference]));
        $result = $this->call($job, 'payment:' . $hash, fn () => $provider->pushPayment($connection, $payment, $invoice, $invoiceLink));
        if ($result->state !== PushResult::SKIPPED) {
            $this->writeLink($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid, $result, $hash, $link, $label);
        }

        return SyncOutcome::fromResult($result, "Payment on invoice {$invoice->number} sent to {$label}.");
    }

    protected function pushContact(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider): SyncOutcome
    {
        // A customer is a contact or a vendor; the invoice that names it knows which.
        $customer = Invoice::query()
            ->setEagerLoads([])
            ->where('company_uuid', $connection->company_uuid)
            ->where('customer_uuid', $job->local_uuid)
            ->orderByDesc('created_at')
            ->first()
            ?->customer;
        if (!$customer) {
            return SyncOutcome::skipped('The customer has no invoice in Ledger.');
        }

        $link = $this->ensureContact($job, $connection, $provider, $customer);

        return SyncOutcome::succeeded(($customer->name ?? 'The customer') . " is linked to a contact in {$provider->label()}.", null, !$link->wasRecentlyCreated && !$link->wasChanged());
    }

    protected function pullPayments(AccountingConnection $connection, AccountingProvider $provider): SyncOutcome
    {
        $pulled = $this->puller->pull($connection);

        // A poll that found nothing is not worth a line in the log every fifteen minutes.
        return SyncOutcome::succeeded("{$pulled['recorded']} payment(s) recorded from {$provider->label()}.", null, $pulled['recorded'] === 0);
    }

    // -- Parts ------------------------------------------------------------------------------

    /**
     * The customer's link, sending the customer first when it has none. A linked contact is left
     * alone unless the user turned contact updates on and something about the customer changed.
     */
    protected function ensureContact(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider, Model $customer): AccountingLink
    {
        $uuid   = (string) ($customer->uuid ?? $customer->getKey());
        $link   = $this->link($connection, AccountingLink::TYPE_CUSTOMER, $uuid);
        $exists = (bool) $link?->existsThere();
        $hash   = hash('sha256', json_encode(Arr::sortRecursive(Arr::except($customer->getAttributes(), ['created_at', 'updated_at', 'deleted_at']))));

        if ($exists && (!$connection->setting('update_contacts') || !$this->can($provider, Capability::PUSH_CONTACTS) || $link->payload_hash === $hash)) {
            return $link;
        }

        $result = $this->call($job, 'contact:' . $hash, fn () => $provider->pushContact($connection, $customer, $exists ? $link : null), false);
        if ($result->state === PushResult::SKIPPED) {
            if ($exists) {
                return $link;
            }

            throw AccountingSyncException::fixRecord($result->message ?: "The customer could not be sent to {$provider->label()}.", 'contact_skipped');
        }

        return $this->writeLink($connection, AccountingLink::TYPE_CUSTOMER, $uuid, $result, $hash, $link, $provider->label());
    }

    /**
     * Queue the payments an invoice already has, now that it is there to pay.
     */
    protected function queuePayments(AccountingSyncJob $job, AccountingConnection $connection, AccountingProvider $provider, Invoice $invoice): void
    {
        if (!$connection->setting('push_payments') || !$this->can($provider, Capability::PUSH_PAYMENTS)) {
            return;
        }

        $payments = Transaction::query()
            ->where('company_uuid', $connection->company_uuid)
            ->where('subject_uuid', $invoice->uuid)
            ->where('type', 'invoice_payment')
            ->where('status', Transaction::STATUS_SUCCESS)
            ->orderBy('created_at')
            ->get();

        foreach ($payments as $payment) {
            if (data_get($payment->meta, 'origin') === $connection->provider || $this->link($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid)) {
                continue;
            }
            $this->queue->enqueue($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $payment->uuid, $job->triggered_by, $job->triggered_by_uuid);
        }
    }

    /**
     * Call the provider with the idempotency key for this job and payload in place.
     *
     * @param callable(): PushResult $push
     * @param bool                   $remember keep the key on the row (not for a contact sent on the way to an invoice)
     */
    protected function call(AccountingSyncJob $job, string $payload, callable $push, bool $remember = true): PushResult
    {
        $key = AccountingSync::keyFor($job, $payload);
        if ($remember) {
            $job->forceFill(['idempotency_key' => $key])->save();
        }

        return AccountingSync::during($job, $key, $push);
    }

    /**
     * Write what the provider returned to the record's link.
     *
     * @throws AccountingSyncException when the provider said it worked but gave no id: a link
     *                                 without one would send the record again as new
     */
    protected function writeLink(AccountingConnection $connection, string $type, string $localUuid, PushResult $result, ?string $hash, ?AccountingLink $link, string $label): AccountingLink
    {
        $link ??= new AccountingLink([
            'company_uuid'    => $connection->company_uuid,
            'connection_uuid' => $connection->uuid,
            'local_type'      => $type,
            'local_uuid'      => $localUuid,
            'origin'          => AccountingLink::ORIGIN_LOCAL,
        ]);

        $externalId = $result->externalId ?? $link->external_id;
        if (empty($externalId)) {
            throw AccountingSyncException::fixRecord("{$label} did not say which record it created.", 'no_external_id');
        }

        $link->fill([
            'external_type'       => $result->externalType ?? $link->external_type,
            'external_id'         => $externalId,
            'external_number'     => $result->externalNumber ?? $link->external_number,
            'external_url'        => $result->externalUrl ?? $link->external_url,
            'external_updated_at' => $result->externalUpdatedAt,
            'payload_hash'        => $hash,
            'state'               => match ($result->state) {
                PushResult::VOIDED          => AccountingLink::STATE_VOIDED,
                PushResult::NEEDS_ATTENTION => AccountingLink::STATE_NEEDS_ATTENTION,
                default                     => AccountingLink::STATE_SYNCED,
            },
            'state_reason'        => $result->state === PushResult::SYNCED ? null : $result->message,
            'data'                => array_merge((array) $link->data, $result->attributes) ?: null,
            'last_synced_at'      => now(),
        ])->save();

        return $link;
    }

    // -- Endings ----------------------------------------------------------------------------

    /**
     * The attempt ended without an exception.
     */
    protected function finish(AccountingSyncJob $job, AccountingConnection $connection, SyncOutcome $outcome, float $started): AccountingSyncJob
    {
        $job->forceFill(match ($outcome->state) {
            AccountingSyncJob::STATE_SUCCEEDED => [
                'state'           => AccountingSyncJob::STATE_SUCCEEDED,
                'attempts'        => $job->attempts + 1,
                'next_attempt_at' => null,
                'finished_at'     => now(),
                'error_class'     => null,
                'error_code'      => null,
                'error_message'   => null,
            ],
            AccountingSyncJob::STATE_SKIPPED => [
                'state'           => AccountingSyncJob::STATE_SKIPPED,
                'next_attempt_at' => null,
                'finished_at'     => now(),
                'error_class'     => null,
                'error_code'      => null,
                // The list shows this as the reason, so a skipped row explains itself.
                'error_message'   => $outcome->summary,
            ],
            default => [
                'state'           => AccountingSyncJob::STATE_QUEUED,
                'next_attempt_at' => $outcome->retryAt,
                'started_at'      => null,
            ],
        })->save();

        if (!$outcome->quiet) {
            $attention = $outcome->state === AccountingSyncJob::STATE_SKIPPED || $outcome->result?->state === PushResult::NEEDS_ATTENTION;
            AccountingSyncLog::note($connection, $attention ? AccountingSyncLog::LEVEL_WARNING : AccountingSyncLog::LEVEL_INFO, $outcome->summary, [
                'sync_job_uuid'   => $job->uuid,
                'attempt'         => $job->attempts,
                'provider_status' => $outcome->result?->providerStatus,
                'correlation_id'  => $outcome->result?->correlationId,
                'duration_ms'     => $this->elapsed($started),
            ]);
        }

        if ($outcome->state === AccountingSyncJob::STATE_SUCCEEDED && !$outcome->quiet) {
            $connection->forceFill(['last_synced_at' => now()])->save();
        }

        return $job;
    }

    /**
     * The attempt threw. What happens next depends on the class of the error:
     *
     *   retry        backoff of 1, 5, 15 and 60 minutes, then 6 hours; failed after 8 attempts
     *   wait         comes back when the provider said; the whole connection waits; not an attempt
     *   reauthorise  the connection needs reconnecting; this row and the rest are held
     *   fix_mapping  blocked until mappings are saved
     *   fix_record   failed with the provider's message
     *   give_up      skipped, never retried by itself
     */
    protected function fail(AccountingSyncJob $job, AccountingConnection $connection, \Throwable $e, float $started): AccountingSyncJob
    {
        $error    = $this->connections->failed($connection, $e);
        $message  = Str::limit($error->message, 1000);
        $attempts = $job->attempts + 1;
        $level    = AccountingSyncLog::LEVEL_WARNING;

        $next = match ($error->class) {
            SyncError::WAIT        => ['state' => AccountingSyncJob::STATE_WAITING, 'next_attempt_at' => $connection->paused_until],
            SyncError::REAUTHORISE => ['state' => AccountingSyncJob::STATE_HELD],
            SyncError::FIX_MAPPING => ['state' => AccountingSyncJob::STATE_BLOCKED],
            SyncError::GIVE_UP     => ['state' => AccountingSyncJob::STATE_SKIPPED, 'attempts' => $attempts, 'finished_at' => now()],
            SyncError::RETRY       => $attempts < SyncQueue::MAX_ATTEMPTS
                ? ['state' => AccountingSyncJob::STATE_QUEUED, 'attempts' => $attempts, 'next_attempt_at' => $this->queue->backoff($attempts)]
                : ['state' => AccountingSyncJob::STATE_FAILED, 'attempts' => $attempts, 'finished_at' => now()],
            default                => ['state' => AccountingSyncJob::STATE_FAILED, 'attempts' => $attempts, 'finished_at' => now()],
        };

        $job->forceFill(array_merge($next, ['error_class' => $error->class, 'error_code' => $error->code, 'error_message' => $message]))->save();

        if ($job->state === AccountingSyncJob::STATE_FAILED) {
            $level = AccountingSyncLog::LEVEL_ERROR;
        }

        $this->reflectOnLink($job, $connection, $error);

        AccountingSyncLog::note($connection, $level, $message, [
            'sync_job_uuid'   => $job->uuid,
            'attempt'         => $job->attempts,
            'provider_status' => $error->providerStatus,
            'provider_body'   => $error->providerBody,
            'correlation_id'  => $error->correlationId,
            'duration_ms'     => $this->elapsed($started),
        ]);

        if ($job->state === AccountingSyncJob::STATE_FAILED) {
            $this->connections->notify($connection, AccountingSyncNeedsAttention::REASON_FAILING, $message);
        }

        return $job;
    }

    /**
     * Show a failure on the record's link, which is what the invoice list reads: a record that
     * failed or is blocked says so and why, and the codes Ledger knows put the link in the state
     * the user settles from the list (changed there, deleted there, out of sync).
     */
    protected function reflectOnLink(AccountingSyncJob $job, AccountingConnection $connection, SyncError $error): void
    {
        if (!$job->local_type || !$job->local_uuid) {
            return;
        }

        $link  = $this->link($connection, $job->local_type, $job->local_uuid);
        $state = match (true) {
            !$link?->existsThere()                                 => null,
            $error->code === SyncError::CODE_CHANGED_THERE         => AccountingLink::STATE_NEEDS_ATTENTION,
            $error->code === SyncError::CODE_DELETED_THERE         => AccountingLink::STATE_DELETED_THERE,
            $error->code === SyncError::CODE_LOCKED_THERE          => AccountingLink::STATE_OUT_OF_SYNC,
            default                                                => null,
        };
        if ($state === null && in_array($job->state, [AccountingSyncJob::STATE_FAILED, AccountingSyncJob::STATE_BLOCKED], true)) {
            $state = AccountingLink::STATE_FAILED;
        }
        if ($state === null) {
            return;
        }

        $link ??= new AccountingLink([
            'company_uuid'    => $connection->company_uuid,
            'connection_uuid' => $connection->uuid,
            'local_type'      => $job->local_type,
            'local_uuid'      => $job->local_uuid,
            'origin'          => AccountingLink::ORIGIN_LOCAL,
        ]);
        $link->forceFill(['state' => $state, 'state_reason' => $error->message])->save();
    }

    /**
     * End a row that cannot be attempted at all.
     */
    protected function close(AccountingSyncJob $job, string $state, string $reason): AccountingSyncJob
    {
        $job->forceFill(['state' => $state, 'finished_at' => now(), 'error_message' => $reason])->save();

        return $job;
    }

    // -- Lookups ----------------------------------------------------------------------------

    protected function invoice(AccountingConnection $connection, ?string $uuid): ?Invoice
    {
        // Without the model's default eager loads (order, template): a sync needs the customer and the lines.
        return Invoice::query()->setEagerLoads([])->with(['customer', 'items'])->where('uuid', $uuid)->where('company_uuid', $connection->company_uuid)->first();
    }

    protected function link(AccountingConnection $connection, string $type, ?string $uuid): ?AccountingLink
    {
        return AccountingLink::query()->where('connection_uuid', $connection->uuid)->where('local_type', $type)->where('local_uuid', $uuid)->first();
    }

    protected function can(AccountingProvider $provider, string $capability): bool
    {
        return !empty($provider->capabilities()[$capability]);
    }

    /**
     * A hash of what an invoice sends: its own fields and its lines. Status and payments are
     * left out, so an invoice that was only viewed or paid is not sent again.
     */
    protected function invoiceHash(Invoice $invoice): string
    {
        return hash('sha256', json_encode([
            'number'   => $invoice->number,
            'date'     => $invoice->date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'currency' => strtoupper((string) $invoice->currency),
            'customer' => $invoice->customer_uuid,
            'subtotal' => (int) $invoice->subtotal,
            'tax'      => (int) $invoice->tax,
            'total'    => (int) $invoice->total_amount,
            'notes'    => (string) $invoice->notes,
            'terms'    => (string) $invoice->terms,
            'items'    => $invoice->items->sortBy(fn ($item) => [(string) $item->created_at, $item->uuid])->values()->map(fn ($item) => [
                'description' => (string) $item->description,
                'quantity'    => (int) $item->quantity,
                'unit_price'  => (int) $item->unit_price,
                'amount'      => (int) $item->amount,
                'tax_rate'    => AccountingMappings::taxKey((string) $item->tax_rate),
                'tax_amount'  => (int) $item->tax_amount,
            ])->all(),
        ]));
    }

    protected function elapsed(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
