<?php

namespace Fleetbase\Ledger\Listeners;

use Fleetbase\Ledger\Events\RefundProcessed;
use Fleetbase\Ledger\Models\Account;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Services\LedgerService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * HandleProcessedRefund Listener.
 *
 * Queued listener that reacts to the RefundProcessed event.
 *
 * Responsibilities:
 *   1. Mark the related invoice as refunded
 *   2. Create a reversal journal entry
 *   3. Mark the GatewayTransaction as processed (idempotency seal)
 */
class HandleProcessedRefund implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    public function __construct(
        protected LedgerService $ledgerService,
    ) {
    }

    /**
     * Handle the RefundProcessed event.
     */
    public function handle(RefundProcessed $event): void
    {
        $response           = $event->response;
        $gatewayTransaction = $event->gatewayTransaction;
        $gateway            = $event->gateway;

        if ($gatewayTransaction->isProcessed()) {
            return;
        }

        try {
            DB::transaction(function () use ($response, $gatewayTransaction, $gateway) {
                $invoiceUuid = $this->resolveInvoiceUuid($response, $gatewayTransaction);
                $invoice     = $invoiceUuid
                    ? Invoice::query()
                        ->without(['customer', 'items', 'template', 'order'])
                        ->where('uuid', $invoiceUuid)
                        ->orWhere('public_id', $invoiceUuid)
                        ->first()
                    : null;

                $amount   = (int) $response->amount;
                $currency = $response->currency ?? $invoice?->currency ?? 'USD';
                // A refund that pays back a credit note: the note already took the sale out of
                // revenue, so the money leaving settles what the customer was owed.
                $creditNote = $this->resolveCreditNote($gatewayTransaction);

                if ($amount > 0) {
                    $refundReference = $gatewayTransaction->public_id ?: $gatewayTransaction->uuid;

                    $transaction = Transaction::create([
                        'company_uuid'       => $gateway->company_uuid,
                        'owner_uuid'         => $invoice?->customer_uuid,
                        'owner_type'         => $invoice?->customer_type,
                        'customer_uuid'      => $invoice?->customer_uuid,
                        'customer_type'      => $invoice?->customer_type,
                        'payer_uuid'         => $gateway->company_uuid,
                        'payer_type'         => \Fleetbase\Models\Company::class,
                        'payee_uuid'         => $invoice?->customer_uuid,
                        'payee_type'         => $invoice?->customer_type,
                        'amount'             => $amount,
                        'net_amount'         => $amount,
                        'currency'           => $currency,
                        'description'        => $creditNote ? "Refund of credit note {$creditNote->number}" : 'Refund for invoice ' . ($invoice?->number ?? $response->gatewayTransactionId),
                        'type'               => 'gateway_refund',
                        'direction'          => 'debit',
                        'status'             => Transaction::STATUS_SUCCESS,
                        'settlement_status'  => data_get($response->data, 'refund_kind') === 'full' ? Transaction::SETTLEMENT_STATUS_REFUNDED : Transaction::SETTLEMENT_STATUS_PARTIALLY_REFUNDED,
                        'payment_method'     => $gateway->driver,
                        'reference'          => $refundReference,
                        'settled_at'         => now(),
                        'settled_amount'     => $amount,
                        'settled_currency'   => $currency,
                        'subject_uuid'       => $invoice?->uuid,
                        'subject_type'       => $invoice ? Invoice::class : null,
                        'context_uuid'       => $invoice?->uuid,
                        'context_type'       => $invoice ? Invoice::class : null,
                    ]);

                    $refundExpense = $creditNote
                        ? $this->systemAccount($gateway->company_uuid, 'AR-DEFAULT', 'Accounts Receivable', Account::TYPE_ASSET, 'Default accounts receivable account')
                        : $this->systemAccount($gateway->company_uuid, 'REFUNDS-DEFAULT', 'Refunds and Reversals', Account::TYPE_EXPENSE, 'Refunds issued through payment gateways.');
                    $cashAccount   = $this->systemAccount($gateway->company_uuid, 'CASH-DEFAULT', 'Cash', Account::TYPE_ASSET, 'Default cash account');

                    $this->ledgerService->createJournalEntry(
                        $refundExpense,
                        $cashAccount,
                        $amount,
                        sprintf('Refund issued via %s - Ref: %s', $gateway->name, $refundReference),
                        [
                            'company_uuid'     => $gateway->company_uuid,
                            'currency'         => $currency,
                            'journal_type'     => $creditNote ? 'credit_note_refund' : 'gateway_refund',
                            'transaction_uuid' => $transaction->uuid,
                            'subject_uuid'     => $invoice?->uuid,
                            'subject_type'     => $invoice ? Invoice::class : null,
                            'meta'             => [
                                'gateway_driver'           => $gateway->driver,
                                'gateway_transaction_id'   => $response->gatewayTransactionId,
                                'gateway_transaction_uuid' => $gatewayTransaction->uuid,
                                'refund_reference'         => $refundReference,
                                'invoice_uuid'             => $invoice?->uuid,
                                'credit_note_uuid'         => $creditNote?->uuid,
                                'taler_refund_uri'         => data_get($response->data, 'taler_refund_uri'),
                            ],
                        ]
                    );

                    $gatewayTransaction->transaction_uuid = $transaction->uuid;
                }

                if ($invoice && $amount > 0) {
                    $previousRefunded = (int) data_get($invoice->meta, 'refunded_amount', 0);
                    $refundedAmount   = min((int) $invoice->total_amount, $previousRefunded + $amount);
                    $meta             = $invoice->meta ?? [];
                    $walletStatus     = data_get($response->data, 'wallet_status');
                    $refundUri        = data_get($response->data, 'taler_refund_uri')
                        ?: data_get($response->data, 'refund_url')
                        ?: data_get($response->rawResponse, 'taler_refund_uri')
                        ?: data_get($response->rawResponse, 'refund_url');
                    $requiresWallet   = $gateway->driver === 'taler' && $walletStatus !== 'accepted';
                    $pendingAmount    = (int) data_get($meta, 'pending_wallet_refund_amount', 0);

                    data_set($meta, 'refunded_amount', $refundedAmount);
                    data_set($meta, 'last_refund_gateway_transaction_uuid', $gatewayTransaction->uuid);
                    data_set($meta, 'pending_wallet_refund_amount', $requiresWallet ? min((int) $invoice->total_amount, $pendingAmount + $amount) : max(0, $pendingAmount - $amount));

                    if ($refundUri) {
                        data_set($meta, 'last_taler_refund_uri', $refundUri);
                    }

                    $invoice->meta   = $meta;
                    // Part of a paid invoice given back for a credit note leaves it paid.
                    $invoice->status = $creditNote && !$requiresWallet && $refundedAmount < (int) $invoice->total_amount ? $invoice->status : $this->invoiceRefundStatus($invoice, $refundedAmount, $requiresWallet);
                    $invoice->save();
                }

                if ($creditNote && $amount > 0) {
                    $creditNote->refunded_amount = min((int) $creditNote->refund_amount, (int) $creditNote->refunded_amount + $amount);
                    $creditNote->refund_status   = $creditNote->refundDue() > 0 ? CreditNote::REFUND_PENDING : CreditNote::REFUND_REFUNDED;
                    $creditNote->refund_method   = in_array($creditNote->refund_method, [null, 'gateway'], true) ? 'gateway' : 'mixed';
                    $creditNote->save();
                }

                $gatewayTransaction->refund_status       = data_get($response->data, 'refund_status', $response->status);
                $gatewayTransaction->refund_accepted_at  = data_get($response->data, 'wallet_status') === 'accepted' ? now() : null;
                $gatewayTransaction->raw_response        = array_merge($gatewayTransaction->raw_response ?? [], [
                    'data' => $response->data,
                ]);
                $gatewayTransaction->processed_at = now();
                $gatewayTransaction->save();
            });

            Log::channel('ledger')->info('Refund processed.', [
                'gateway'                  => $gateway->driver,
                'gateway_transaction_uuid' => $gatewayTransaction->uuid,
            ]);
        } catch (\Throwable $e) {
            Log::channel('ledger')->error('HandleProcessedRefund: failed.', [
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function resolveInvoiceUuid($response, $gatewayTransaction): ?string
    {
        return data_get($response->data, 'invoice_uuid')
            ?: data_get($response->rawResponse, 'metadata.invoice_uuid')
            ?: data_get($response->rawResponse, 'invoice_uuid')
            ?: data_get($gatewayTransaction->raw_response, 'invoice_uuid')
            ?: data_get($gatewayTransaction->raw_response, 'data.invoice_uuid');
    }

    /**
     * The credit note a refund pays back, when the refund was made for one.
     */
    private function resolveCreditNote($gatewayTransaction): ?CreditNote
    {
        $uuid = data_get($gatewayTransaction->raw_response, 'credit_note_uuid');

        return $uuid && CreditNote::ready() ? CreditNote::where('uuid', $uuid)->lockForUpdate()->first() : null;
    }

    private function invoiceRefundStatus(Invoice $invoice, int $refundedAmount, bool $requiresWallet): string
    {
        $fullyRefunded = $refundedAmount >= (int) $invoice->total_amount;

        if ($requiresWallet) {
            return $fullyRefunded ? 'refund_pending' : 'partial_refund_pending';
        }

        return $fullyRefunded ? 'refunded' : 'partial';
    }

    private function systemAccount(string $companyUuid, string $code, string $name, string $type, string $description): Account
    {
        return Account::updateOrCreate(
            ['company_uuid' => $companyUuid, 'code' => $code],
            [
                'name'              => $name,
                'type'              => $type,
                'description'       => $description,
                'is_system_account' => true,
                'status'            => 'active',
            ]
        );
    }
}
