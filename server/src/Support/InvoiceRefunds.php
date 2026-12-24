<?php

namespace Fleetbase\Ledger\Support;

use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;

/**
 * What of an invoice's payments can still go back, and through which gateway payment. Asked by the
 * invoice's own refund action and by a credit note that has to give money back.
 */
class InvoiceRefunds
{
    /** What has gone back to the customer already, in the smallest currency unit. */
    public static function refunded(Invoice $invoice): int
    {
        return (int) data_get($invoice->meta, 'refunded_amount', 0);
    }

    /** What was paid and has not gone back. */
    public static function remaining(Invoice $invoice): int
    {
        return max(0, (int) $invoice->amount_paid - static::refunded($invoice));
    }

    /**
     * The gateway payments on an invoice that can still be refunded, newest first, each with the
     * most it can give back.
     */
    public static function refundable(Invoice $invoice): array
    {
        if (in_array($invoice->status, ['draft', 'void', 'cancelled', 'refunded'], true)) {
            return [];
        }

        $remainingInvoiceAmount = static::remaining($invoice);

        if ($remainingInvoiceAmount <= 0) {
            return [];
        }

        $paymentReferences = static::paymentReferences($invoice);

        $gatewayTransactions = GatewayTransaction::query()
            ->with('gateway')
            ->where('company_uuid', $invoice->company_uuid)
            ->whereIn('type', ['purchase', 'webhook_event'])
            ->whereIn('status', ['succeeded', 'refunded'])
            ->where(function ($query) use ($invoice, $paymentReferences) {
                $query->where('raw_response->invoice_uuid', $invoice->uuid)
                    ->orWhere('raw_response->data->invoice_uuid', $invoice->uuid)
                    ->orWhere('raw_response->metadata->invoice_uuid', $invoice->uuid);

                if ($paymentReferences->isNotEmpty()) {
                    $query->orWhereIn('gateway_reference_id', $paymentReferences->all());
                }
            })
            ->orderByDesc('created_at')
            ->get()
            ->unique(fn (GatewayTransaction $transaction) => $transaction->gateway_uuid . ':' . $transaction->gateway_reference_id)
            ->values();

        return $gatewayTransactions
            ->map(function (GatewayTransaction $transaction) use ($invoice, $remainingInvoiceAmount) {
                $paidAmount     = (int) ($transaction->amount ?: $invoice->amount_paid);
                $refundedAmount = (int) GatewayTransaction::where('company_uuid', $invoice->company_uuid)
                    ->where('gateway_uuid', $transaction->gateway_uuid)
                    ->where('type', 'refund')
                    ->whereNotIn('status', ['failed'])
                    ->where(function ($query) use ($transaction) {
                        $query->where('gateway_reference_id', $transaction->gateway_reference_id)
                            ->orWhere('raw_response->original_gateway_reference_id', $transaction->gateway_reference_id)
                            ->orWhere('raw_response->order_id', $transaction->gateway_reference_id)
                            ->orWhere('raw_response->data->order_id', $transaction->gateway_reference_id);
                    })
                    ->sum('amount');
                $remainingPaymentAmount = max(0, $paidAmount - $refundedAmount);
                $refundableAmount       = min($remainingInvoiceAmount, $remainingPaymentAmount);

                if (!$transaction->gateway || $refundableAmount <= 0) {
                    return null;
                }

                return [
                    'id'                       => $transaction->public_id,
                    'uuid'                     => $transaction->uuid,
                    'gateway_transaction_id'   => $transaction->gateway_reference_id,
                    'amount'                   => $paidAmount,
                    'currency'                 => $transaction->currency ?? $invoice->currency,
                    'refunded_amount'          => $refundedAmount,
                    'refundable_amount'        => $refundableAmount,
                    'status'                   => $transaction->status,
                    'created_at'               => optional($transaction->created_at)->toISOString(),
                    'requires_customer_action' => $transaction->gateway->driver === 'taler',
                    'gateway'                  => [
                        'id'        => $transaction->gateway->public_id ?? $transaction->gateway->uuid,
                        'uuid'      => $transaction->gateway->uuid,
                        'public_id' => $transaction->gateway->public_id,
                        'name'      => $transaction->gateway->name,
                        'driver'    => $transaction->gateway->driver,
                    ],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public static function paymentReferences(Invoice $invoice)
    {
        return Transaction::where('company_uuid', $invoice->company_uuid)
            ->where('context_uuid', $invoice->uuid)
            ->where('type', 'invoice_payment')
            ->whereNotNull('reference')
            ->pluck('reference')
            ->filter()
            ->values();
    }
}
