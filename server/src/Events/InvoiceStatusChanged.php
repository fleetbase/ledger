<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An invoice's status changed, by any path: the console, the API, a payment, a cancelled order,
 * a superseded draft or a restore.
 *
 * The more specific events (`InvoiceSent`, `InvoicePaid`, `InvoiceVoided`) follow it for the
 * statuses they cover. Dispatched after the surrounding database transaction commits.
 */
class InvoiceStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param Invoice     $invoice        the invoice, already in its new status
     * @param string|null $previousStatus the status it had before
     * @param string|null $reason         why it changed, when the caller knows (`order_canceled`, `superseded`, ...)
     */
    public function __construct(public Invoice $invoice, public ?string $previousStatus = null, public ?string $reason = null)
    {
    }

    /**
     * The status the invoice has now.
     */
    public function status(): ?string
    {
        return $this->invoice->status;
    }
}
