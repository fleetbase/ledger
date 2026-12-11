<?php

namespace Fleetbase\Ledger\Events;

use Fleetbase\Ledger\Models\Journal;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A journal entry was posted to the books: every debit and credit Ledger records goes through
 * this, whatever caused it (an invoice, a payment, a wallet transfer, a hand-written entry).
 *
 * Dispatched once the transaction that posted it has committed.
 */
class JournalPosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public Journal $journal)
    {
    }
}
