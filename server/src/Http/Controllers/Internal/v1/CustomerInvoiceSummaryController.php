<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Ledger\Http\Controllers\LedgerResourceController;
use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Http\JsonResponse;

/**
 * What a customer's details show of their invoices: how many there are, how many are still
 * unpaid, and the ones due first. Guarded as invoices are.
 */
class CustomerInvoiceSummaryController extends LedgerResourceController
{
    /**
     * The resource whose permissions guard this endpoint.
     *
     * @var string
     */
    public $resource = 'invoice';

    /** Statuses of an invoice that is out and not yet settled. */
    private const UNPAID = ['sent', 'viewed', 'partial', 'overdue'];

    /**
     * GET /invoices/customer/{customer}/summary.
     */
    public function show(string $customer): JsonResponse
    {
        $invoices = Invoice::where(['company_uuid' => session('company'), 'customer_uuid' => $customer]);
        $unpaid   = (clone $invoices)->whereIn('status', self::UNPAID);

        return response()->json([
            'total'  => (clone $invoices)->count(),
            'unpaid' => (clone $unpaid)->count(),
            'next'   => (clone $unpaid)->orderByRaw('due_date is null')->orderBy('due_date')->limit(3)->get()
                ->map(fn (Invoice $invoice) => [
                    'id'       => $invoice->uuid,
                    'number'   => $invoice->number,
                    'status'   => $invoice->status,
                    'currency' => $invoice->currency,
                    'balance'  => (int) $invoice->balance,
                    'due_date' => $invoice->due_date?->toDateString(),
                ]),
        ]);
    }
}
