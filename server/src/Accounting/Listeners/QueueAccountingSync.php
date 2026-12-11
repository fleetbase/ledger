<?php

namespace Fleetbase\Ledger\Accounting\Listeners;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceVoided;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Puts an invoice's moments on the accounting sync queue, for every accounting system the
 * invoice's company is connected to:
 *
 *   InvoiceSent             the invoice is sent there (when the connection syncs on send)
 *   InvoiceSaved            an invoice that is already there is updated
 *   InvoiceVoided           an invoice that is already there is voided
 *   InvoicePaymentRecorded  the payment is sent, unless it came from that system
 *
 * It only writes queue rows. Whether a record really goes is decided when its row is worked on.
 * Not queued itself: the events fire after the transaction commits, and a row is one insert.
 */
class QueueAccountingSync
{
    /** The events this listens to. */
    public const EVENTS = [InvoiceSent::class, InvoiceSaved::class, InvoiceVoided::class, InvoicePaymentRecorded::class];

    /**
     * A connection in any of these takes new rows: a paused one sends them when it is resumed,
     * one that needs reconnecting holds them until it is back.
     */
    protected const LISTENING = [
        AccountingConnection::STATUS_CONNECTED, AccountingConnection::STATUS_PAUSED, AccountingConnection::STATUS_NEEDS_RECONNECT,
    ];

    public function __construct(protected AccountingProviderRegistry $providers, protected SyncQueue $queue)
    {
    }

    public function handle(object $event): void
    {
        try {
            match (true) {
                $event instanceof InvoiceSent            => $this->sent($event->invoice),
                $event instanceof InvoiceSaved           => $this->saved($event->invoice),
                $event instanceof InvoiceVoided          => $this->voided($event->invoice),
                $event instanceof InvoicePaymentRecorded => $this->paid($event),
                default                                  => null,
            };
        } catch (\Throwable $e) {
            // Whatever fired the event (a person saving an invoice, a payment webhook) must not
            // fail because the books could not be queued.
            Log::channel('ledger')->error('[Accounting sync] An invoice event could not be queued.', [
                'event'        => class_basename($event),
                'invoice_uuid' => $event->invoice->uuid ?? null,
                'error'        => $e->getMessage(),
            ]);
        }
    }

    protected function sent(Invoice $invoice): void
    {
        foreach ($this->connections($invoice, Capability::PUSH_INVOICES) as $connection) {
            if ($connection->setting('trigger') === AccountingConnection::TRIGGER_ON_SEND) {
                $this->queue->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
            }
        }
    }

    protected function saved(Invoice $invoice): void
    {
        foreach ($this->connections($invoice, Capability::UPDATE_INVOICES) as $connection) {
            // Only an invoice that went before is updated; a new one waits to be sent.
            if ($this->link($connection, $invoice)) {
                $this->queue->enqueue($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
            }
        }
    }

    protected function voided(Invoice $invoice): void
    {
        foreach ($this->connections($invoice, Capability::VOID_INVOICES) as $connection) {
            if ($this->link($connection, $invoice)?->existsThere()) {
                $this->queue->enqueue($connection, AccountingSyncJob::ACTION_VOID_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
            }
        }
    }

    protected function paid(InvoicePaymentRecorded $event): void
    {
        $invoice = $event->invoice;

        foreach ($this->connections($invoice, Capability::PUSH_PAYMENTS) as $connection) {
            // A payment that system recorded is never sent back to it.
            if (!$connection->setting('push_payments') || $event->origin === $connection->provider) {
                continue;
            }

            // The invoice is there, or about to be: otherwise there is nothing to pay.
            $there = $this->link($connection, $invoice)?->existsThere()
                || $this->queue->hasOpen($connection, AccountingSyncJob::ACTION_PUSH_INVOICE, AccountingLink::TYPE_INVOICE, $invoice->uuid);
            if ($there) {
                $this->queue->enqueue($connection, AccountingSyncJob::ACTION_PUSH_PAYMENT, AccountingLink::TYPE_PAYMENT, $event->transaction->uuid);
            }
        }
    }

    /**
     * The company's connections whose provider is installed and can do what is asked.
     *
     * @return Collection<int, AccountingConnection>
     */
    protected function connections(Invoice $invoice, string $capability): Collection
    {
        if (!$invoice->company_uuid || $this->providers->keys() === []) {
            return collect();
        }

        return AccountingConnection::query()
            ->where('company_uuid', $invoice->company_uuid)
            ->whereIn('status', static::LISTENING)
            ->whereIn('provider', $this->providers->keys())
            ->get()
            ->filter(fn (AccountingConnection $connection) => !empty($this->providers->get($connection->provider)->capabilities()[$capability]))
            ->values();
    }

    protected function link(AccountingConnection $connection, Invoice $invoice): ?AccountingLink
    {
        return AccountingLink::query()
            ->where('connection_uuid', $connection->uuid)
            ->where('local_type', AccountingLink::TYPE_INVOICE)
            ->where('local_uuid', $invoice->uuid)
            ->first();
    }
}
