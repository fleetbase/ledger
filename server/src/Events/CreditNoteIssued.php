<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A credit note was issued against an invoice: the invoice's balance and its journals are already
 * changed. A refund it owes is paid after this event. Dispatched after the transaction commits.
 */
class CreditNoteIssued implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public CreditNote $creditNote, public Invoice $invoice)
    {
    }
}
