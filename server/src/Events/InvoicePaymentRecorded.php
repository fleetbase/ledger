<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A payment was recorded against an invoice: in full or in part, by a person, a gateway, a
 * driver's cash or another system.
 *
 * `InvoicePaid` only fires when a payment settles the invoice. This event fires for every
 * payment, with the transaction that carries its amount, date, method and reference.
 * Dispatched after the surrounding database transaction commits.
 */
class InvoicePaymentRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param Invoice     $invoice     the invoice, with the payment already applied
     * @param Transaction $transaction the payment: `amount`, `settled_at` (the date it was received), `payment_method`, `reference`
     * @param string      $origin      Who recorded it: `manual`, `gateway`, `driver-cash`, `public`, or the key of the
     *                                 system it came from (an accounting provider, for example). A listener that sends
     *                                 payments to another system skips the ones that system originated.
     */
    public function __construct(public Invoice $invoice, public Transaction $transaction, public string $origin = 'manual')
    {
    }

    /**
     * The amount of this payment, in the smallest currency unit.
     */
    public function amount(): int
    {
        return (int) $this->transaction->amount;
    }
}
