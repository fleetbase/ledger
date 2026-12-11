<?php

use Fleetbase\Ledger\Events\InvoiceDeleted;
use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceVoided;
use Fleetbase\Ledger\Listeners\SendInvoiceLifecycleWebhook;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\TestSupport\EventRecorder;
use Fleetbase\TestSupport\LoggerManager;

if (!function_exists('logger')) {
    // Core's lifecycle event logs through Laravel's logger() helper when it cannot load its model.
    function logger(): Psr\Log\LoggerInterface
    {
        return new Psr\Log\NullLogger();
    }
}

class InvoiceWebhookListenerProbe extends SendInvoiceLifecycleWebhook
{
    public array $built          = [];
    public ?Throwable $exception = null;

    protected function lifecycleEvent($invoice, string $name): object
    {
        if ($this->exception) {
            throw $this->exception;
        }

        return (object) ['invoice' => $invoice->uuid, 'name' => $name];
    }
}

beforeEach(function () {
    EventRecorder::reset();
    LoggerManager::$records = [];
});

test('sent, paid, voided and payment-recorded invoices are re-fired as webhook lifecycle events', function () {
    $invoice  = (new Invoice())->forceFill(['uuid' => 'invoice-webhook', 'status' => 'sent']);
    $listener = new InvoiceWebhookListenerProbe();

    $listener->handle(new InvoiceSent($invoice));
    $listener->handle(new InvoicePaid($invoice));
    $listener->handle(new InvoiceVoided($invoice, 'sent'));
    $listener->handle(new InvoicePaymentRecorded($invoice, new Transaction()));
    // Not a webhook moment of its own: the model's own deleted event covers it.
    $listener->handle(new InvoiceDeleted($invoice));
    $listener->handle((object) ['invoice' => $invoice]);

    expect(array_map(fn ($event) => $event->name, EventRecorder::$events))->toBe(['sent', 'paid', 'voided', 'payment_recorded'])
        ->and(EventRecorder::$events[0]->invoice)->toBe('invoice-webhook');
});

test('a webhook that cannot be built is logged and never thrown', function () {
    $invoice             = (new Invoice())->forceFill(['uuid' => 'invoice-webhook', 'status' => 'paid']);
    $listener            = new InvoiceWebhookListenerProbe();
    $listener->exception = new RuntimeException('no session');

    $listener->handle(new InvoicePaid($invoice));

    expect(EventRecorder::$events)->toBe([])
        ->and(LoggerManager::$records)->toHaveCount(1)
        ->and(LoggerManager::$records[0]['context'])->toBe(['invoice_uuid' => 'invoice-webhook', 'event' => 'invoice.paid', 'error' => 'no session']);
});

test('the webhook catalogue names every invoice event an endpoint can subscribe to', function () {
    expect(SendInvoiceLifecycleWebhook::catalogue())->toBe([
        'invoice.created', 'invoice.updated', 'invoice.deleted', 'invoice.sent', 'invoice.paid', 'invoice.voided', 'invoice.payment_recorded',
    ]);
});

test('the listener builds a core lifecycle event named for the invoice moment', function () {
    // Core's event reads the request, session and database; the accounting harness sets them up,
    // so this file also runs on its own.
    Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld::boot();
    $invoice = (new Invoice())->forceFill(['uuid' => 'invoice-webhook', 'public_id' => 'invoice_webhook', 'status' => 'sent']);
    $method  = new ReflectionMethod(SendInvoiceLifecycleWebhook::class, 'lifecycleEvent');
    $method->setAccessible(true);

    $event = $method->invoke(new SendInvoiceLifecycleWebhook(), $invoice, 'sent');

    expect($event)->toBeInstanceOf(Fleetbase\Events\ResourceLifecycleEvent::class)
        ->and($event->broadcastAs())->toBe('invoice.sent');

    Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld::tearDown();
});
