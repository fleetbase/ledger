<?php

namespace Fleetbase\Ledger\Listeners;

use Fleetbase\Events\ResourceLifecycleEvent;
use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceVoided;
use Illuminate\Support\Facades\Log;

/**
 * Sends an invoice's business moments to webhook endpoints and socket channels, the way
 * Fleet-Ops sends an order's: `invoice.sent`, `invoice.paid`, `invoice.voided` and
 * `invoice.payment_recorded`. (`invoice.created`, `invoice.updated` and `invoice.deleted` come
 * from the model itself.).
 *
 * It re-fires each as a core `ResourceLifecycleEvent`, which core's webhook listener delivers.
 */
class SendInvoiceLifecycleWebhook
{
    /**
     * The webhook event name for each Ledger event.
     */
    public const EVENT_NAMES = [
        InvoiceSent::class            => 'sent',
        InvoicePaid::class            => 'paid',
        InvoiceVoided::class          => 'voided',
        InvoicePaymentRecorded::class => 'payment_recorded',
    ];

    /**
     * The names as webhook endpoints list them, for core's event catalogue.
     *
     * @return string[]
     */
    public static function catalogue(): array
    {
        return ['invoice.created', 'invoice.updated', 'invoice.deleted', 'invoice.sent', 'invoice.paid', 'invoice.voided', 'invoice.payment_recorded'];
    }

    public function handle(object $event): void
    {
        $name = static::EVENT_NAMES[get_class($event)] ?? null;
        if (!$name || !isset($event->invoice)) {
            return;
        }

        try {
            event($this->lifecycleEvent($event->invoice, $name));
        } catch (\Throwable $e) {
            // A webhook that cannot be built never undoes what happened to the invoice.
            Log::channel('ledger')->warning('[Ledger] Invoice lifecycle webhook could not be sent.', [
                'invoice_uuid' => $event->invoice->uuid ?? null,
                'event'        => 'invoice.' . $name,
                'error'        => $e->getMessage(),
            ]);
        }
    }

    protected function lifecycleEvent($invoice, string $name): object
    {
        return new ResourceLifecycleEvent($invoice, $name);
    }
}
