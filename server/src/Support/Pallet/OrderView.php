<?php

namespace Fleetbase\Ledger\Support\Pallet;

use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Fleetbase\Ledger\Support\Permissions;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\Shipment;
use Illuminate\Support\Facades\DB;

/** What Ledger adds to a sales order as Pallet shows it: under `ext.ledger` on a list row and on the document. */
class OrderView
{
    /** A row of the list: how many invoices, and where the money stands. One small query a row. */
    public static function row(SalesOrder $order): ?array
    {
        $invoices = DB::table('ledger_invoices')->where('company_uuid', $order->company_uuid)->where('subject_type', Extension::SUBJECT)->where('subject_uuid', $order->uuid)->whereNull('deleted_at')
            ->whereNotIn('status', InvoiceEvents::VOID_STATUSES)->orderBy('id')->get(['number', 'status', 'total_amount', 'balance']);
        if ($invoices->isEmpty()) {
            return null;
        }

        return ['count' => $invoices->count(), 'number' => $invoices->first()->number, 'state' => static::state($invoices), 'balance' => (int) $invoices->sum('balance'), 'total' => (int) $invoices->sum('total_amount')];
    }

    /** Where the money of some invoices stands, in one word: `paid`, `part` (some of it in) or `open`. */
    public static function state($invoices): string
    {
        $owed = (int) $invoices->sum('balance');

        return match (true) {
            $owed === 0                                  => $invoices->every(fn ($invoice) => $invoice->status === 'credited') ? 'credited' : 'paid',
            $owed < (int) $invoices->sum('total_amount') => 'part',
            default                                      => 'open',
        };
    }

    public static function document(SalesOrder $order): ?array
    {
        $invoices = OrderInvoices::of($order);
        $isOwn    = OrderInvoices::isOwnChannel($order);
        if ($invoices->isEmpty() && !$isOwn) {
            // sold and billed where it came from
            return null;
        }
        $notes  = CreditNote::whereIn('invoice_uuid', $invoices->pluck('uuid'))->orderBy('id')->get();
        $live   = $invoices->reject(fn (Invoice $invoice) => InvoiceEvents::isVoidStatus($invoice->status));
        $left   = OrderInvoices::draft($order);
        $why    = Permissions::refusal('create') ?? OrderInvoices::refusal($order);

        return [
            'currency'     => $order->currency,
            'is_automatic' => Extension::isAutomatic($order->company_uuid),
            'state'        => $live->isEmpty() ? 'none' : static::state($live),
            'total'        => (int) $live->sum('total_amount'),
            'paid'         => (int) $live->sum('amount_paid'),
            'balance'      => (int) $live->sum('balance'),
            'credited'     => (int) $notes->sum('total_amount'),
            'uninvoiced'   => ['units' => $left['units'], 'total' => $left['total']],
            // some of it left the warehouse already: with no invoice, it is not one that is "invoiced when it ships"
            'has_shipped'  => Shipment::where('sales_order_uuid', $order->uuid)->whereIn('status', ['shipped', 'delivered'])->exists(),
            'can_create'   => $why === null,
            'refusal'      => $why,
            'can_view'     => Permissions::refusal('view') === null,
            'invoices'     => $invoices->map(fn (Invoice $invoice) => [
                'id'          => $invoice->public_id,
                'uuid'        => $invoice->uuid,
                'number'      => $invoice->number,
                'status'      => $invoice->status,
                'date'        => $invoice->date?->toDateString(),
                'due_date'    => $invoice->due_date?->toDateString(),
                'currency'    => $invoice->currency,
                'total'       => (int) $invoice->total_amount,
                'paid'        => (int) $invoice->amount_paid,
                'balance'     => (int) $invoice->balance,
                'credited'    => (int) $notes->where('invoice_uuid', $invoice->uuid)->sum('total_amount'),
                'shipment'    => data_get($invoice->meta, 'pallet.shipment_number'),
                'is_void'     => InvoiceEvents::isVoidStatus($invoice->status),
                // a customer can open and pay it once it is issued and something is owed
                'can_pay'     => !in_array($invoice->status, ['draft', ...InvoiceEvents::VOID_STATUSES], true) && (int) $invoice->balance > 0,
                'is_orphaned' => data_get($invoice->meta, 'pallet.shipment_undone_at') !== null,
            ])->values()->all(),
            'credit_notes' => $notes->map(fn (CreditNote $note) => [
                'id'            => $note->public_id,
                'uuid'          => $note->uuid,
                'number'        => $note->number,
                'date'          => $note->date?->toDateString(),
                'total'         => (int) $note->total_amount,
                'applied'       => (int) $note->applied_amount,
                'refund'        => (int) $note->refund_amount,
                'refunded'      => (int) $note->refunded_amount,
                'kept'          => $note->unapplied(),
                'refund_status' => $note->refund_status,
                'refund_method' => $note->refund_method,
                'invoice'       => $invoices->firstWhere('uuid', $note->invoice_uuid)?->number,
                'invoice_id'    => $invoices->firstWhere('uuid', $note->invoice_uuid)?->public_id,
                'return'        => data_get($note->meta, 'source.number'),
            ])->values()->all(),
        ];
    }

    /** Invoices and credit notes on the order's history. */
    public static function timeline(SalesOrder $order): array
    {
        $invoices = OrderInvoices::of($order);
        $events   = [];
        foreach ($invoices as $invoice) {
            $events[] = ['kind' => 'ledger', 'label' => 'Ledger', 'action' => "Invoice {$invoice->number} issued", 'id' => "ledger-invoice-{$invoice->uuid}", 'at' => $invoice->created_at?->toIso8601String(), 'by' => null, 'why' => data_get($invoice->meta, 'pallet.shipment_number'), 'meta' => ['invoice' => $invoice->number, 'amount' => (int) $invoice->total_amount]];
            if ($invoice->paid_at) {
                $events[] = ['kind' => 'ledger', 'label' => 'Ledger', 'action' => "Invoice {$invoice->number} paid", 'id' => "ledger-paid-{$invoice->uuid}", 'at' => $invoice->paid_at->toIso8601String(), 'by' => null, 'why' => null, 'meta' => ['invoice' => $invoice->number]];
            }
        }
        foreach (CreditNote::whereIn('invoice_uuid', $invoices->pluck('uuid'))->orderBy('id')->get() as $note) {
            $events[] = ['kind' => 'ledger', 'label' => 'Ledger', 'action' => "Credit note {$note->number} issued", 'id' => "ledger-credit-{$note->uuid}", 'at' => $note->created_at?->toIso8601String(), 'by' => null, 'why' => data_get($note->meta, 'source.number'), 'meta' => ['credit_note' => $note->number, 'amount' => (int) $note->total_amount]];
        }

        return $events;
    }
}
