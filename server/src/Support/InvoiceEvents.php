<?php

namespace Fleetbase\Ledger\Support;

use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceStatusChanged;
use Fleetbase\Ledger\Events\InvoiceVoided;
use Fleetbase\Ledger\Models\Invoice;

/**
 * Announces what happened to an invoice, the same way from every path that changes one.
 *
 * Most status changes go through the model and reach `InvoiceObserver`. A few do not: the
 * revenue lifecycle writes a status quietly so the observer does not run it a second time, and
 * a new purchase rate voids an order's earlier drafts in one query. Those paths call
 * `statusChanged()` themselves, so a listener never has to know which path it was.
 */
class InvoiceEvents
{
    /**
     * The statuses of an invoice that no longer asks its customer for money.
     */
    public const VOID_STATUSES = ['void', 'voided', 'cancelled', 'canceled'];

    /**
     * Whether a status is one of the void or cancelled statuses.
     */
    public static function isVoidStatus(?string $status): bool
    {
        return in_array($status, self::VOID_STATUSES, true);
    }

    /**
     * Announce that an invoice's status changed: `InvoiceStatusChanged`, then the event for the
     * status it reached (`InvoiceSent`, `InvoicePaid` or `InvoiceVoided`).
     *
     * @param Invoice     $invoice        the invoice, already in its new status
     * @param string|null $previousStatus the status it had before
     * @param string|null $reason         why, when the caller knows
     */
    public static function statusChanged(Invoice $invoice, ?string $previousStatus, ?string $reason = null): void
    {
        $status = $invoice->status;
        if ($status === $previousStatus) {
            return;
        }

        event(new InvoiceStatusChanged($invoice, $previousStatus, $reason));

        if ($status === 'sent' && in_array($previousStatus, [null, '', 'draft'], true)) {
            event(new InvoiceSent($invoice));
        }

        if ($status === 'paid') {
            event(new InvoicePaid($invoice));
        }

        if (self::isVoidStatus($status) && !self::isVoidStatus($previousStatus)) {
            event(new InvoiceVoided($invoice, $previousStatus, $reason));
        }
    }
}
