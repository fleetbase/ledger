<?php

namespace Fleetbase\Ledger\Observers;

use Fleetbase\Ledger\Events\InvoiceCreated;
use Fleetbase\Ledger\Events\InvoiceDeleted;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Services\RevenueLifecycleService;
use Fleetbase\Ledger\Support\InvoiceEvents;

class InvoiceObserver
{
    public function __construct(protected RevenueLifecycleService $revenueLifecycleService)
    {
    }

    /**
     * Handle the Invoice "created" event.
     *
     * @return void
     */
    public function created(Invoice $invoice)
    {
        event(new InvoiceCreated($invoice));
    }

    /**
     * Handle the Invoice "updated" event.
     *
     * @return void
     */
    public function updated(Invoice $invoice)
    {
        if (!$invoice->wasChanged('status')) {
            return;
        }

        $previousStatus = (string) $invoice->getOriginal('status');

        // InvoiceStatusChanged, then InvoiceSent, InvoicePaid or InvoiceVoided for the status reached.
        InvoiceEvents::statusChanged($invoice, $previousStatus);

        if (InvoiceEvents::isVoidStatus($invoice->status)) {
            $this->revenueLifecycleService->handleInvoiceCanceled($invoice, $previousStatus);
        }
    }

    public function deleting(Invoice $invoice): void
    {
        if ($invoice->isForceDeleting()) {
            return;
        }

        $this->revenueLifecycleService->handleInvoiceDeleting($invoice);
    }

    public function deleted(Invoice $invoice): void
    {
        if ($invoice->isForceDeleting()) {
            return;
        }

        event(new InvoiceDeleted($invoice));
    }

    public function restored(Invoice $invoice): void
    {
        $this->revenueLifecycleService->handleInvoiceRestored($invoice);
    }
}
