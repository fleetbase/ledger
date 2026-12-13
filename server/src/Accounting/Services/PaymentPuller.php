<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Contracts\AccountingProvider;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Brings payments recorded in the accounting system into Ledger.
 *
 * The provider only reports what was paid there. This matches each payment to a linked invoice,
 * records the new ones on it (with `origin` = the provider key, so they are never sent back)
 * and links them, so a payment is recorded once however often it is reported.
 */
class PaymentPuller
{
    /** Each pull reaches back this far before the last one, so nothing falls between two polls. */
    public const OVERLAP_MINUTES = 5;

    public function __construct(
        protected AccountingProviderRegistry $providers,
        protected ConnectionManager $connections,
        protected InvoiceService $invoices,
    ) {
    }

    /**
     * Whether payments are pulled for a connection at all: its provider can report them and the
     * user has not turned it off.
     */
    public function wanted(AccountingConnection $connection): bool
    {
        return $this->providers->has($connection->provider)
            && !empty($this->providers->get($connection->provider)->capabilities()[Capability::PULL_PAYMENTS])
            && (bool) $connection->setting('pull_payments');
    }

    /**
     * Pull once. A payment that cannot be recorded is noted in the sync log and skipped: one bad
     * payment never stops the rest. A failure of the provider call itself is thrown, for the
     * queue to classify.
     *
     * @return array{recorded: int, skipped: int, flagged: int} how many were recorded, already known or not ours, and noted for a person
     */
    public function pull(AccountingConnection $connection): array
    {
        $summary = ['recorded' => 0, 'skipped' => 0, 'flagged' => 0];
        if (!$this->wanted($connection)) {
            return $summary;
        }

        $provider = $this->providers->get($connection->provider);
        $this->connections->freshCredential($connection);

        $started  = now();
        $since    = ($connection->last_pulled_at ?? $connection->connected_at)?->copy()->subMinutes(static::OVERLAP_MINUTES);
        $payments = $provider->pullPayments($connection, $since);
        $complete = true;

        foreach ($payments as $payment) {
            try {
                $summary[$this->take($connection, $provider, $payment)]++;
            } catch (\Throwable $e) {
                $complete = false;
                $summary['flagged']++;
                Log::channel('ledger')->warning('[Accounting sync] A payment from the provider could not be recorded.', ['connection' => $connection->public_id, 'payment' => $payment->externalId, 'error' => $e->getMessage()]);
                AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, "A payment recorded in {$provider->label()} ({$payment->externalId}) could not be recorded in Ledger: {$e->getMessage()}", [], true);
            }
        }

        // A payment that threw may only have hit a passing problem: the next pull starts from the
        // same place and tries it again. Links keep the others from being recorded twice.
        if ($complete) {
            $connection->forceFill(['last_pulled_at' => $started])->save();
        }

        return $summary;
    }

    /**
     * Deal with one reported payment. Returns which count it belongs to.
     */
    protected function take(AccountingConnection $connection, AccountingProvider $provider, PulledPayment $payment): string
    {
        $label = $provider->label();
        $known = AccountingLink::query()
            ->where('connection_uuid', $connection->uuid)
            ->where('local_type', AccountingLink::TYPE_PAYMENT)
            ->where('external_id', $payment->externalId)
            ->first();

        if ($payment->status === 'deleted') {
            if (!$known || $known->state === AccountingLink::STATE_DELETED_THERE) {
                return 'skipped';
            }
            // Ledger is not changed by itself: a person decides what the deletion means here.
            $known->forceFill(['state' => AccountingLink::STATE_DELETED_THERE, 'state_reason' => "Deleted in {$label}."])->save();
            AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, "A payment ({$payment->externalId}) was deleted in {$label}. Ledger still has it: remove or refund it here if it should go.");

            return 'flagged';
        }

        if ($known) {
            // Recorded on an earlier pull, or one Ledger sent there itself.
            return 'skipped';
        }

        $invoiceLink = AccountingLink::query()
            ->where('connection_uuid', $connection->uuid)
            ->where('local_type', AccountingLink::TYPE_INVOICE)
            ->where('external_id', $payment->invoiceExternalId)
            ->first();
        $invoice = $invoiceLink ? Invoice::query()->where('uuid', $invoiceLink->local_uuid)->first() : null;

        if (!$invoice) {
            // Most payments in the organisation are for invoices Ledger never sent: not worth a line in the user's log.
            Log::channel('ledger')->debug('[Accounting sync] Skipped a payment for an invoice that is not linked.', ['connection' => $connection->public_id, 'payment' => $payment->externalId, 'invoice' => $payment->invoiceExternalId]);

            return 'skipped';
        }

        if ($payment->currency !== null && strcasecmp($payment->currency, (string) $invoice->currency) !== 0) {
            return $this->flag($connection, "A payment in {$label} ({$payment->externalId}) on invoice {$invoice->number} is in {$payment->currency}, not the invoice's {$invoice->currency}. It was not recorded in Ledger.");
        }

        $balance = (int) $invoice->balance;
        $amount  = min($payment->amount, $balance);
        if ($amount <= 0 || InvoiceEvents::isVoidStatus($invoice->status)) {
            return $this->flag($connection, "A payment in {$label} ({$payment->externalId}) on invoice {$invoice->number} was not recorded in Ledger: the invoice has nothing left to pay here.");
        }

        DB::transaction(function () use ($connection, $payment, $invoice, $amount) {
            $this->invoices->recordPayment($invoice, $amount, [
                'payment_method'   => $connection->provider,
                'reference'        => $payment->externalId,
                'paid_at'          => $payment->paidAt,
                'origin'           => $connection->provider,
                'transaction_meta' => array_filter([
                    'accounting_provider'    => $connection->provider,
                    'accounting_external_id' => $payment->externalId,
                    'accounting_reference'   => $payment->reference,
                    'accounting_amount'      => $payment->amount,
                ], fn ($value) => $value !== null),
            ]);

            $transaction = Transaction::query()
                ->where('subject_uuid', $invoice->uuid)
                ->where('type', 'invoice_payment')
                ->where('payment_method', $connection->provider)
                ->where('reference', $payment->externalId)
                ->orderByDesc('created_at')
                ->firstOrFail();

            AccountingLink::create([
                'company_uuid'        => $connection->company_uuid,
                'connection_uuid'     => $connection->uuid,
                'local_type'          => AccountingLink::TYPE_PAYMENT,
                'local_uuid'          => $transaction->uuid,
                'external_type'       => 'Payment',
                'external_id'         => $payment->externalId,
                'external_updated_at' => $payment->updatedAt,
                'origin'              => AccountingLink::ORIGIN_PROVIDER,
                'state'               => AccountingLink::STATE_SYNCED,
                'data'                => $payment->attributes ?: null,
                'last_synced_at'      => now(),
            ]);
        });

        if ($amount < $payment->amount) {
            AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, "A payment in {$label} ({$payment->externalId}) was for more than invoice {$invoice->number} still owed in Ledger. Only what was owed was recorded.");
        }

        return 'recorded';
    }

    /**
     * Note something a person should look at, once a day at most: the same payment is reported
     * again on every pull that overlaps it.
     */
    protected function flag(AccountingConnection $connection, string $summary): string
    {
        AccountingSyncLog::note($connection, AccountingSyncLog::LEVEL_WARNING, $summary, [], true);

        return 'flagged';
    }
}
