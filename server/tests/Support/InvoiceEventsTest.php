<?php

use Fleetbase\Ledger\Events\InvoiceDeleted;
use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceStatusChanged;
use Fleetbase\Ledger\Events\InvoiceVoided;
use Fleetbase\Ledger\Events\JournalPosted;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Journal;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Fleetbase\Ledger\Support\PaymentMethods;
use Fleetbase\TestSupport\EventRecorder;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

function invoiceEventsInvoice(string $status): Invoice
{
    return (new Invoice())->forceFill(['uuid' => 'invoice-events', 'status' => $status]);
}

function invoiceEventsRecorded(): array
{
    return array_map(fn (object $event): string => class_basename($event), EventRecorder::$events);
}

beforeEach(function () {
    EventRecorder::reset();
});

test('a status that did not change announces nothing', function () {
    InvoiceEvents::statusChanged(invoiceEventsInvoice('sent'), 'sent');

    expect(EventRecorder::$events)->toBe([]);
});

test('an invoice that becomes sent is announced as sent only the first time', function () {
    InvoiceEvents::statusChanged(invoiceEventsInvoice('sent'), 'draft');
    InvoiceEvents::statusChanged(invoiceEventsInvoice('sent'), null);
    InvoiceEvents::statusChanged(invoiceEventsInvoice('sent'), 'viewed');
    InvoiceEvents::statusChanged(invoiceEventsInvoice('sent'), 'cancelled', 'invoice_restored');

    expect(invoiceEventsRecorded())->toBe([
        'InvoiceStatusChanged', 'InvoiceSent',
        'InvoiceStatusChanged', 'InvoiceSent',
        'InvoiceStatusChanged',
        'InvoiceStatusChanged',
    ])
        ->and(EventRecorder::$events[0]->status())->toBe('sent')
        ->and(EventRecorder::$events[0]->previousStatus)->toBe('draft')
        ->and(EventRecorder::$events[5]->reason)->toBe('invoice_restored');
});

test('a paid invoice is announced as paid, and a void one as voided once with its reason', function () {
    InvoiceEvents::statusChanged(invoiceEventsInvoice('paid'), 'partial');
    InvoiceEvents::statusChanged(invoiceEventsInvoice('void'), 'draft', 'superseded');
    InvoiceEvents::statusChanged(invoiceEventsInvoice('cancelled'), 'void');

    expect(invoiceEventsRecorded())->toBe([
        'InvoiceStatusChanged', 'InvoicePaid',
        'InvoiceStatusChanged', 'InvoiceVoided',
        'InvoiceStatusChanged',
    ])
        ->and(EventRecorder::$events[3]->previousStatus)->toBe('draft')
        ->and(EventRecorder::$events[3]->reason)->toBe('superseded');
});

test('void statuses are the four spellings Ledger has used', function () {
    expect(array_map(fn ($status) => InvoiceEvents::isVoidStatus($status), ['void', 'voided', 'cancelled', 'canceled', 'draft', null]))
        ->toBe([true, true, true, true, false, false]);
});

test('every invoice and journal event waits for the database transaction to commit', function () {
    $invoice     = invoiceEventsInvoice('sent');
    $transaction = (new Transaction())->forceFill(['uuid' => 'transaction-events', 'amount' => 1250]);
    $events      = [
        new InvoiceSaved($invoice, true),
        new InvoiceSent($invoice),
        new InvoiceStatusChanged($invoice, 'draft'),
        new InvoicePaid($invoice),
        new InvoiceVoided($invoice, 'sent', 'user'),
        new InvoiceDeleted($invoice),
        new InvoicePaymentRecorded($invoice, $transaction, 'gateway'),
        new JournalPosted(new Journal()),
    ];

    foreach ($events as $event) {
        expect($event)->toBeInstanceOf(ShouldDispatchAfterCommit::class);
    }

    expect($events[0]->created)->toBeTrue()
        ->and((new InvoiceSaved($invoice))->created)->toBeFalse()
        ->and($events[6]->amount())->toBe(1250)
        ->and($events[6]->origin)->toBe('gateway')
        ->and((new InvoicePaymentRecorded($invoice, $transaction))->origin)->toBe('manual');
});

test('payment methods list the built in ones, then what extensions add, with other last', function () {
    expect(array_keys(PaymentMethods::all()))->toBe(['bank_transfer', 'cash', 'cheque', 'credit_card', 'debit_card', 'paypal', 'stripe', 'other'])
        ->and(PaymentMethods::has('mobile_money'))->toBeFalse()
        ->and(PaymentMethods::label('mobile_money'))->toBe('Mobile Money');

    PaymentMethods::register('mobile_money', 'M-Money', ['icon' => 'mobile-screen', 'description' => 'Paid from a phone wallet']);
    PaymentMethods::register('cash', 'Cash in hand');

    expect(array_keys(PaymentMethods::all()))->toBe(['bank_transfer', 'cash', 'cheque', 'credit_card', 'debit_card', 'paypal', 'stripe', 'mobile_money', 'other'])
        ->and(PaymentMethods::all()['mobile_money'])->toBe(['key' => 'mobile_money', 'label' => 'M-Money', 'icon' => 'mobile-screen', 'description' => 'Paid from a phone wallet'])
        ->and(PaymentMethods::has('mobile_money'))->toBeTrue()
        ->and(PaymentMethods::has('cash'))->toBeTrue()
        ->and(PaymentMethods::label('cash'))->toBe('Cash in hand')
        ->and(PaymentMethods::label('mobile_money'))->toBe('M-Money');

    PaymentMethods::forget('mobile_money');
    PaymentMethods::forget('cash');

    expect(PaymentMethods::has('mobile_money'))->toBeFalse()
        ->and(PaymentMethods::label('cash'))->toBe('Cash');
});
