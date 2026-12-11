<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An invoice was voided or cancelled and no longer asks its customer for money.
 *
 * Dispatched after the surrounding database transaction commits.
 */
class InvoiceVoided implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param Invoice     $invoice        the invoice, in status `void` or `cancelled`
     * @param string|null $previousStatus the status it had before
     * @param string|null $reason         why, when the caller knows (`user`, `order_canceled`, `superseded`, ...)
     */
    public function __construct(public Invoice $invoice, public ?string $previousStatus = null, public ?string $reason = null)
    {
    }
}
