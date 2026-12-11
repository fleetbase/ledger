<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An invoice was settled in full. Dispatched after the surrounding database transaction commits,
 * so a listener (queued or not) reads the paid invoice and its payment.
 */
class InvoicePaid implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    /**
     * The invoice instance.
     */
    public Invoice $invoice;

    /**
     * Create a new event instance.
     *
     * @return void
     */
    public function __construct(Invoice $invoice)
    {
        $this->invoice = $invoice;
    }
}
