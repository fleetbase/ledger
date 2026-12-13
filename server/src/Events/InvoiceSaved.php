<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An invoice was written with its line items and totals in place.
 *
 * `InvoiceCreated` fires when the invoice row is inserted, before its line items exist. This
 * event fires once per write, after the line items are saved and the totals recalculated, so a
 * listener that reads the lines (an accounting sync, a document store) sees the whole invoice.
 * It is dispatched after the surrounding database transaction commits.
 */
class InvoiceSaved implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param Invoice $invoice the invoice, with its lines and totals written
     * @param bool    $created true when this write created the invoice, false when it changed one
     */
    public function __construct(public Invoice $invoice, public bool $created = false)
    {
    }
}
