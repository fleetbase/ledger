<?php

use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Services\CreditNoteService;
use Fleetbase\Ledger\Services\InvoiceService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Credit notes on ordinary Ledger invoices: what they take off an invoice, what they post, and how
 * what was paid goes back. Runs on Pallet's test case (see LedgerPalletWorld); skipped without it.
 */
beforeEach(function () {
    if (!function_exists('peopleTables')) {
        $this->markTestSkipped('Runs on the Laravel test case Pallet brings.');
    }
    require_once __DIR__ . '/LedgerPalletWorld.php';
    Mail::fake();
    Notification::fake();
    ledgerPalletWorld();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->notes = app(CreditNoteService::class);
});

test('credit notes: units of a line come off an unpaid invoice with their tax, and revenue is reversed for them', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 4, 1000, 9], ['Fitting', 1, 500, 0]]);
    expect((int) $invoice->total_amount)->toBe(4860)->and((int) $invoice->balance)->toBe(4860);

    $can = $this->notes->creditable($invoice);
    expect($can)->toMatchArray(['total' => 4860, 'credited' => 0, 'remaining' => 4860, 'outstanding' => 4860, 'refundable' => 0, 'refusal' => null]);

    $note = $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'reason' => 'One was scratched']);
    expect($note->number)->toStartWith('CN-')
        ->and([(int) $note->subtotal, (int) $note->tax, (int) $note->total_amount, (int) $note->applied_amount, (int) $note->refund_amount])->toBe([1000, 90, 1090, 1090, 0])
        ->and($note->refund_status)->toBeNull()
        ->and($note->items)->toHaveCount(1)
        ->and((int) $note->items[0]->quantity)->toBe(1);

    $invoice = $invoice->fresh();
    // part of it is back in the books already, so it cannot be voided whole
    expect(fn () => app(InvoiceService::class)->void($invoice))->toThrow(InvalidArgumentException::class, 'credit notes');
    expect((int) $invoice->balance)->toBe(3770)->and($invoice->status)->toBe('sent')->and((int) data_get($invoice->meta, 'credited_amount'))->toBe(1090)
        ->and(ledgerJournals($this->company))->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 4860], ['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 1090]])
        ->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(3770);

    // paying what is left settles it: the credit counts for the rest
    app(InvoiceService::class)->recordPayment($invoice, 3770);
    expect($invoice->fresh()->status)->toBe('paid')->and((int) $invoice->fresh()->balance)->toBe(0)->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(0);

    $left = collect($this->notes->creditable($invoice->fresh())['lines'])->keyBy('description');
    expect($left['Widget'])->toMatchArray(['credited_quantity' => 1, 'remaining_quantity' => 3, 'remaining_amount' => 3000, 'remaining_tax' => 270]);
});

test('credit notes: more than a line has, more than the invoice, nothing at all and a void invoice are refused', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 2, 1000, 0]]);
    $line    = $invoice->items[0]->uuid;

    expect(fn () => $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 3]]]))->toThrow(InvalidArgumentException::class, 'only 2 can still be credited')
        ->and(fn () => $this->notes->issue($invoice, ['lines' => [['description' => 'Goodwill', 'amount' => 2500]]]))->toThrow(InvalidArgumentException::class, 'left to credit')
        ->and(fn () => $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 0]]]))->toThrow(InvalidArgumentException::class, 'credit something')
        ->and(fn () => $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => (string) Str::uuid(), 'quantity' => 1]]]))->toThrow(InvalidArgumentException::class, 'not on invoice')
        ->and(CreditNote::where('invoice_uuid', $invoice->uuid)->count())->toBe(0);

    $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 2]]]);
    expect($invoice->fresh()->status)->toBe('credited')->and((int) $invoice->fresh()->balance)->toBe(0)
        ->and(fn () => $this->notes->issue($invoice, ['lines' => [['description' => 'More', 'amount' => 1]]]))->toThrow(InvalidArgumentException::class, 'credited in full');

    $void = ledgerInvoice($this->company, [['Widget', 1, 1000, 0]]);
    app(InvoiceService::class)->void($void, 'Wrong customer');
    expect(fn () => $this->notes->issue($void->fresh(), ['lines' => [['description' => 'Any', 'amount' => 100]]]))->toThrow(InvalidArgumentException::class, 'void');
});

test('credit notes: the same source never makes two', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 2, 1000, 0]]);
    $first   = $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'source_key' => 'test:one']);
    $again   = $this->notes->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'source_key' => 'test:one']);

    expect($again->uuid)->toBe($first->uuid)->and(CreditNote::where('invoice_uuid', $invoice->uuid)->count())->toBe(1)->and((int) $invoice->fresh()->balance)->toBe(1000);
});

test('credit notes: on a paid invoice the money goes back through the gateway that took it, and the books follow', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 4, 1000, 9]]);
    $paid    = 'pay_' . Str::random(8);
    ledgerGatewayPayment($invoice, 4360, $paid);
    expect($invoice->fresh()->status)->toBe('paid');

    $note = $this->notes->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 2], ['description' => 'Restocking fee', 'amount' => -200, 'tax_rate' => 9]], 'reason' => 'Returned']);

    // 2 × 1000 − 200 = 1800, tax 162
    expect([(int) $note->total_amount, (int) $note->applied_amount, (int) $note->refund_amount, (int) $note->refunded_amount])->toBe([1962, 0, 1962, 1962])
        ->and($note->refund_status)->toBe(CreditNote::REFUND_REFUNDED)->and($note->refund_method)->toBe('gateway')
        ->and(LedgerPalletFakeDriver::$refunds)->toBe([['payment' => $paid, 'amount' => 1962, 'credit_note' => $note->uuid]])
        ->and(ledgerJournals($this->company, 'credit_note'))->toBe([['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 1962]])
        ->and(ledgerJournals($this->company, 'credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 1962]])
        // nothing is owed either way, and cash holds what the customer still paid for
        ->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(0)
        ->and(ledgerBalance($this->company, 'CASH-DEFAULT'))->toBe(4360 - 1962)
        ->and(ledgerBalance($this->company, 'REV-DEFAULT'))->toBe(-(4360 - 1962));

    $invoice = $invoice->fresh();
    expect($invoice->status)->toBe('paid')->and((int) data_get($invoice->meta, 'refunded_amount'))->toBe(1962)->and((int) $invoice->balance)->toBe(0)
        ->and($this->notes->creditable($invoice))->toMatchArray(['credited' => 1962, 'remaining' => 2398, 'refundable' => 2398]);
});

test('credit notes: a gateway that refuses leaves the refund owed, and trying again pays it once', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 1, 1000, 0]]);
    ledgerGatewayPayment($invoice, 1000);
    LedgerPalletFakeDriver::$refuses = true;

    $note = $this->notes->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect($note->refund_status)->toBe(CreditNote::REFUND_FAILED)->and((int) $note->refunded_amount)->toBe(0)->and($this->notes->refundOutstanding($note))->toBe(1000)
        ->and(data_get($note->meta, 'refunds.0.message'))->toBe('The card was closed.')
        ->and(ledgerJournals($this->company, 'credit_note_refund'))->toBe([]);

    LedgerPalletFakeDriver::$refuses = false;
    $note                            = $this->notes->refund($note);
    $this->notes->refund($note->fresh());
    expect($note->fresh()->refund_status)->toBe(CreditNote::REFUND_REFUNDED)->and(LedgerPalletFakeDriver::$refunds)->toHaveCount(1)->and($this->notes->refundOutstanding($note->fresh()))->toBe(0)
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('credit notes: money no gateway took is recorded as given back by hand, and may be kept as credit instead', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 2, 1000, 0]]);
    app(InvoiceService::class)->recordPayment($invoice, 2000, ['payment_method' => 'bank_transfer']);

    $kept = $this->notes->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'refund' => false]);
    expect([(int) $kept->applied_amount, (int) $kept->refund_amount, $kept->unapplied()])->toBe([0, 0, 1000])->and($kept->refund_status)->toBeNull()
        ->and(Transaction::where('company_uuid', $this->company)->where('type', 'credit_note_refund')->count())->toBe(0)
        // the customer's credit sits in receivables as money owed to them
        ->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(-1000);

    $back = $this->notes->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect([(int) $back->refund_amount, (int) $back->refunded_amount, $back->refund_method, $back->refund_status])->toBe([1000, 1000, 'manual', CreditNote::REFUND_REFUNDED])
        ->and(LedgerPalletFakeDriver::$refunds)->toBe([])
        ->and(Transaction::where('company_uuid', $this->company)->where('type', 'credit_note_refund')->value('amount'))->toEqual(1000)
        ->and(ledgerJournals($this->company, 'credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 1000]])
        ->and((int) data_get($invoice->fresh()->meta, 'refunded_amount'))->toBe(1000);
});

test('credit notes: part paid, a credit first takes what is still owed and gives back only the rest', function () {
    $invoice = ledgerInvoice($this->company, [['Widget', 4, 1000, 0]]);
    app(InvoiceService::class)->recordPayment($invoice, 3000);

    $note = $this->notes->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 2]]]);
    expect([(int) $note->total_amount, (int) $note->applied_amount, (int) $note->refund_amount])->toBe([2000, 1000, 1000])
        ->and($invoice->fresh()->status)->toBe('paid')->and((int) $invoice->fresh()->balance)->toBe(0)
        ->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(0)->and(ledgerBalance($this->company, 'CASH-DEFAULT'))->toBe(2000);
});
