<?php

use Fleetbase\Ledger\Events\CreditNoteIssued;
use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoiceStatusChanged;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Tests\CreditNotes\CreditNoteWorld as World;
use Fleetbase\Ledger\Tests\CreditNotes\FakeGatewayDriver;
use Illuminate\Support\Str;

/*
 * Credit notes on Ledger invoices: what they take off an invoice, what they post, and how what was
 * paid goes back. On Ledger's own migrations and real services (see CreditNoteWorld).
 */
beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

test('units of a line come off an unpaid invoice with their tax, and revenue is reversed for them', function () {
    $invoice = World::invoice([['Widget', 4, 1000, 9], ['Fitting', 1, 500, 0]]);
    expect((int) $invoice->total_amount)->toBe(4860)->and((int) $invoice->balance)->toBe(4860);

    expect(World::notes()->creditable($invoice))->toMatchArray(['total' => 4860, 'credited' => 0, 'remaining' => 4860, 'outstanding' => 4860, 'refundable' => 0, 'currency' => 'SGD', 'refusal' => null]);

    $note = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'reason' => ' One was scratched ', 'notes' => 'Photo on file', 'date' => '2026-12-01']);
    expect($note->number)->toMatch('/^CN-\d{6}$/')
        ->and($note->status)->toBe(CreditNote::STATUS_ISSUED)
        ->and($note->date->toDateString())->toBe('2026-12-01')
        ->and([$note->subtotal, $note->tax, $note->total_amount, $note->applied_amount, $note->refund_amount, $note->refunded_amount])->toBe([1000, 90, 1090, 1090, 0, 0])
        ->and([$note->refund_status, $note->refund_method, $note->reason, $note->notes, $note->currency])->toBe([null, null, 'One was scratched', 'Photo on file', 'SGD'])
        ->and([$note->company_uuid, $note->invoice_uuid, $note->customer_uuid])->toBe([World::COMPANY, $invoice->uuid, $invoice->customer_uuid])
        ->and($note->refundDue())->toBe(0)->and($note->unapplied())->toBe(0)
        ->and($note->items)->toHaveCount(1)
        ->and($note->items[0]->only(['invoice_item_uuid', 'description', 'quantity', 'unit_price', 'amount', 'tax_rate', 'tax_amount']))->toBe(['invoice_item_uuid' => $invoice->items[0]->uuid, 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 1000, 'amount' => 1000, 'tax_rate' => 9.0, 'tax_amount' => 90])
        // the note belongs to its invoice, and its lines to the invoice's
        ->and($note->invoice->is($invoice))->toBeTrue()
        ->and($note->items[0]->creditNote->is($note))->toBeTrue()
        ->and($note->items[0]->invoiceItem->is($invoice->items[0]))->toBeTrue()
        ->and($invoice->creditNotes()->pluck('uuid')->all())->toBe([$note->uuid]);

    // told once, with the note and its invoice
    $told = World::events(CreditNoteIssued::class);
    expect($told)->toHaveCount(1)->and($told[0]->creditNote->uuid)->toBe($note->uuid)->and($told[0]->invoice->uuid)->toBe($invoice->uuid);

    $invoice = $invoice->fresh();
    expect((int) $invoice->balance)->toBe(3770)->and($invoice->status)->toBe('sent')->and((int) data_get($invoice->meta, 'credited_amount'))->toBe(1090)->and($invoice->creditApplied())->toBe(1090)
        ->and(World::journals())->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 4860], ['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 1090]])
        ->and(World::balance('AR-DEFAULT'))->toBe(3770)
        ->and(data_get($note->meta, 'revenue_reversed'))->toBeTrue()
        ->and(data_get($note->meta, 'journal_uuid'))->not->toBeNull();

    // part of it is back in the books already, so it cannot be voided whole
    expect(fn () => World::invoices()->void($invoice))->toThrow(InvalidArgumentException::class, 'An invoice with credit notes cannot be voided. Credit what is left of it instead.');

    // paying what is left settles it: the credit counts for the rest
    World::invoices()->recordPayment($invoice, 3770);
    $invoice = $invoice->fresh();
    expect($invoice->status)->toBe('paid')->and((int) $invoice->balance)->toBe(0)->and((int) $invoice->amount_paid)->toBe(3770)->and(World::balance('AR-DEFAULT'))->toBe(0);

    $left = collect(World::notes()->creditable($invoice)['lines'])->keyBy('description');
    expect($left['Widget'])->toMatchArray(['uuid' => $invoice->items[0]->uuid, 'quantity' => 4, 'unit_price' => 1000, 'amount' => 4000, 'tax_rate' => 9.0, 'tax_amount' => 360, 'credited_quantity' => 1, 'remaining_quantity' => 3, 'remaining_amount' => 3000, 'remaining_tax' => 270])
        ->and($left['Fitting'])->toMatchArray(['credited_quantity' => 0, 'remaining_quantity' => 1, 'remaining_amount' => 500, 'remaining_tax' => 0]);
});

test('the last units of a line take what is left of it, so the parts add up to the whole', function () {
    $invoice = World::invoice([['Odd', 3, 333, 7]]);
    $line    = $invoice->items[0]->uuid;
    expect([(int) $invoice->subtotal, (int) $invoice->tax])->toBe([999, 70]);

    $first  = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 1]]]);
    $second = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 1]]]);
    expect([$first->subtotal, $first->tax, $second->subtotal, $second->tax])->toBe([333, 23, 333, 23])
        ->and($invoice->fresh()->status)->toBe('sent');

    $last = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 1]]]);
    expect([$last->subtotal, $last->tax])->toBe([333, 24])
        ->and(CreditNote::where('invoice_uuid', $invoice->uuid)->sum('total_amount'))->toEqual(1069);

    // nobody paid, and nothing is owed any more
    $invoice = $invoice->fresh();
    expect($invoice->status)->toBe('credited')->and((int) $invoice->balance)->toBe(0)->and($invoice->paid_at)->toBeNull()
        ->and(World::balance('AR-DEFAULT'))->toBe(0)->and(World::balance('REV-DEFAULT'))->toBe(0)
        ->and(World::events(InvoicePaid::class))->toBe([])
        ->and(collect(World::events(InvoiceStatusChanged::class))->map(fn ($event) => $event->invoice->status)->last())->toBe('credited');
});

test('a line may have an amount of its own: goodwill, a fee kept back, or units at another price', function () {
    $invoice = World::invoice([['Widget', 4, 1000, 9]]);
    $line    = $invoice->items[0]->uuid;

    $note = World::notes()->issue($invoice, ['lines' => [
        // two units, at less than they were invoiced at; the line's own tax rate
        ['invoice_item_uuid' => $line, 'quantity' => 2, 'amount' => 1800],
        // a fee kept back, with the tax on it
        ['description' => 'Restocking fee', 'amount' => -200, 'tax_rate' => 9],
        // tax said outright, and a price a unit
        ['description' => 'Freight', 'amount' => 300, 'quantity' => 3, 'unit_price' => 100, 'tax_amount' => 5, 'meta' => ['kind' => 'freight']],
        // nothing but an amount
        ['amount' => '50'],
        // a line with no units and no amount of its own is left out
        ['invoice_item_uuid' => $line, 'quantity' => 0],
    ]]);

    $items = $note->items->map(fn ($item) => [$item->invoice_item_uuid, $item->description, $item->quantity, $item->unit_price, $item->amount, $item->tax_rate, $item->tax_amount])->all();
    expect($items)->toBe([
        [$line, 'Widget', 2, 1000, 1800, 9.0, 162],
        [null, 'Restocking fee', 1, -200, -200, 9.0, -18],
        [null, 'Freight', 3, 100, 300, 0.0, 5],
        [null, 'Credit', 1, 50, 50, 0.0, 0],
    ])
        ->and($note->items[2]->meta)->toBe(['kind' => 'freight'])
        ->and([$note->subtotal, $note->tax, $note->total_amount])->toBe([1950, 149, 2099])
        ->and(World::journals('credit_note'))->toBe([['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 2099]]);

    // the units are taken, the amount credited against the line is what was said
    expect(World::notes()->creditable($invoice->fresh())['lines'][0])->toMatchArray(['credited_quantity' => 2, 'remaining_quantity' => 2, 'remaining_amount' => 2200, 'remaining_tax' => 198]);

    // an amount against a line with no units given takes none of its units; a null is a value not given
    $more = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $line, 'amount' => 100, 'quantity' => null, 'tax_rate' => null, 'unit_price' => null], ['description' => 'Sorry', 'amount' => 10, 'quantity' => null]]]);
    expect($more->items->map(fn ($item) => [$item->description, $item->quantity, $item->unit_price, $item->amount, $item->tax_rate, $item->tax_amount])->all())->toBe([['Widget', 0, 1000, 100, 9.0, 9], ['Sorry', 1, 10, 10, 0.0, 0]])
        ->and(World::notes()->creditable($invoice->fresh())['lines'][0]['remaining_quantity'])->toBe(2);
});

test('more than a line has, more than the invoice, nothing at all and a void invoice are refused', function () {
    $invoice = World::invoice([['Widget', 2, 1000, 0]]);
    $line    = $invoice->items[0]->uuid;
    $refused = fn (array $lines) => fn () => World::notes()->issue($invoice, ['lines' => $lines]);

    expect($refused([['invoice_item_uuid' => $line, 'quantity' => 3]]))->toThrow(InvalidArgumentException::class, 'Widget: only 2 can still be credited.')
        // asked for in two lines of one note
        ->and($refused([['invoice_item_uuid' => $line, 'quantity' => 1], ['invoice_item_uuid' => $line, 'quantity' => 2]]))->toThrow(InvalidArgumentException::class, 'Widget: only 1 can still be credited.')
        ->and($refused([['description' => 'Goodwill', 'amount' => 2500]]))->toThrow(InvalidArgumentException::class, "Only 2000 of invoice {$invoice->number} is left to credit, in its smallest currency unit, and this would credit 2500.")
        ->and($refused([['invoice_item_uuid' => $line, 'quantity' => 0]]))->toThrow(InvalidArgumentException::class, 'A credit note has to credit something. Say how many of which line.')
        ->and($refused([]))->toThrow(InvalidArgumentException::class, 'A credit note has to credit something.')
        ->and($refused([['description' => 'A fee and nothing else', 'amount' => -100]]))->toThrow(InvalidArgumentException::class, 'A credit note has to credit something.')
        ->and($refused([['invoice_item_uuid' => (string) Str::uuid(), 'quantity' => 1]]))->toThrow(InvalidArgumentException::class, "A line to credit is not on invoice {$invoice->number}.")
        ->and($refused([['description' => 'No line and no amount', 'quantity' => 1]]))->toThrow(InvalidArgumentException::class, 'A credit note line needs an invoice line or an amount of its own.')
        // nothing was written by any of them
        ->and(CreditNote::count())->toBe(0)
        ->and(World::journals('credit_note'))->toBe([])
        ->and((int) $invoice->fresh()->balance)->toBe(2000);

    World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $line, 'quantity' => 2]]]);
    expect($invoice->fresh()->status)->toBe('credited')
        ->and(World::notes()->refusal($invoice->fresh()))->toBe("Invoice {$invoice->number} is credited in full already.")
        ->and($refused([['description' => 'More', 'amount' => 1]]))->toThrow(InvalidArgumentException::class, 'is credited in full already');

    $void = World::invoice([['Widget', 1, 1000, 0]]);
    World::invoices()->void($void, 'Wrong customer');
    expect(World::notes()->refusal($void->fresh()))->toBe("Invoice {$void->number} is void, so there is nothing to credit.")
        ->and(World::notes()->creditable($void->fresh())['refusal'])->toContain('is void')
        ->and(fn () => World::notes()->issue($void->fresh(), ['lines' => [['description' => 'Any', 'amount' => 100]]]))->toThrow(InvalidArgumentException::class, 'is void, so there is nothing to credit');
});

test('the same source never makes two, and a number is used only while nobody has it', function () {
    $invoice = World::invoice([['Widget', 3, 1000, 0]]);
    $ask     = ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'source_key' => ' test:one ', 'number' => 'CN-2026-0001', 'meta' => ['source' => ['type' => 'test', 'number' => 'RET-1']]];
    $first   = World::notes()->issue($invoice, $ask);
    $again   = World::notes()->issue($invoice, $ask);

    expect($again->uuid)->toBe($first->uuid)->and($again->relationLoaded('items'))->toBeTrue()
        ->and($first->number)->toBe('CN-2026-0001')->and($first->source_key)->toBe('test:one')
        ->and(CreditNote::where('invoice_uuid', $invoice->uuid)->count())->toBe(1)->and((int) $invoice->fresh()->balance)->toBe(2000)
        ->and(World::events(CreditNoteIssued::class))->toHaveCount(1);

    // a note taken away still holds its source and its number
    $first->delete();
    expect(World::notes()->issue($invoice, $ask)->uuid)->toBe($first->uuid);

    $other = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'number' => 'CN-2026-0001']);
    expect($other->number)->not->toBe('CN-2026-0001')->toStartWith('CN-')->and($other->source_key)->toBeNull();
});

test('a credit note takes its number prefix from the invoice settings, and the day when none is given', function () {
    World::setting('ledger.invoice-settings', ['credit_note_prefix' => 'CR']);
    $invoice = World::invoice([['Widget', 2, 1000, 0]]);
    $note    = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect($note->number)->toMatch('/^CR-\d{6}$/')->and($note->date->toDateString())->toBe(now()->toDateString());

    // made without a number or a date, it gets both
    $bare = CreditNote::create(['company_uuid' => World::COMPANY, 'invoice_uuid' => $invoice->uuid, 'total_amount' => 1]);
    expect($bare->number)->toMatch('/^CR-\d{6}$/')->and($bare->date->toDateString())->toBe(now()->toDateString())
        ->and(CreditNote::generateNumber('X', 2))->toMatch('/^X-\d{2}$/');
});

test('an invoice whose revenue was never recognised is credited without a journal entry', function () {
    $invoice = World::invoice([['Widget', 2, 1000, 0]], isRecognised: false);
    $note    = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);

    expect(World::journals())->toBe([])
        ->and(data_get($note->meta, 'revenue_reversed'))->toBeFalse()->and(data_get($note->meta, 'journal_uuid'))->toBeNull()
        ->and(World::notes()->show($note)['is_posted'])->toBeFalse()
        ->and(World::logged('info'))->toContain('[Ledger] Credit note issued for an invoice with no recognised revenue; no journal entry posted.')
        ->and((int) $invoice->fresh()->balance)->toBe(1000);
});

test('on a paid invoice the money goes back through the gateway that took it, and the books follow', function () {
    $invoice = World::invoice([['Widget', 4, 1000, 9]]);
    World::gatewayPayment($invoice, 4360, 'pay_one');
    expect($invoice->fresh()->status)->toBe('paid')
        ->and(World::notes()->creditable($invoice->fresh()))->toMatchArray(['outstanding' => 0, 'refundable' => 4360]);

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 2], ['description' => 'Restocking fee', 'amount' => -200, 'tax_rate' => 9]], 'reason' => 'Returned']);

    // 2 × 1000 − 200 = 1800, tax 162
    expect([$note->total_amount, $note->applied_amount, $note->refund_amount, $note->refunded_amount])->toBe([1962, 0, 1962, 1962])
        ->and($note->refund_status)->toBe(CreditNote::REFUND_REFUNDED)->and($note->refund_method)->toBe('gateway')
        ->and(FakeGatewayDriver::$refunds)->toBe([['payment' => 'pay_one', 'amount' => 1962, 'credit_note' => $note->uuid, 'kind' => 'partial']])
        ->and(World::journals('credit_note'))->toBe([['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 1962]])
        ->and(World::journals('credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 1962]])
        ->and(World::journals('gateway_refund'))->toBe([])
        // nothing is owed either way, and cash holds what the customer still paid for
        ->and(World::balance('AR-DEFAULT'))->toBe(0)
        ->and(World::balance('CASH-DEFAULT'))->toBe(4360 - 1962)
        ->and(World::balance('REV-DEFAULT'))->toBe(-(4360 - 1962));

    // the attempt is kept on the note
    expect(data_get($note->meta, 'refunds'))->toHaveCount(1)
        ->and(data_get($note->meta, 'refunds.0'))->toMatchArray(['gateway' => 'Fake Pay', 'driver' => 'fake', 'payment' => 'pay_one', 'amount' => 1962, 'ok' => true, 'status' => 'succeeded', 'reference' => 'pay_one', 'refund_url' => null]);

    // the gateway's refund says which note it paid back, and the books' transaction says so in words
    $refund = GatewayTransaction::where('type', 'refund')->first();
    expect(data_get($refund->raw_response, 'credit_note_uuid'))->toBe($note->uuid)->and(data_get($refund->raw_response, 'invoice_uuid'))->toBe($invoice->uuid)
        ->and(Transaction::where('type', 'gateway_refund')->value('description'))->toBe("Refund of credit note {$note->number}");

    // part of a paid invoice given back leaves it paid
    $invoice = $invoice->fresh();
    expect($invoice->status)->toBe('paid')->and((int) data_get($invoice->meta, 'refunded_amount'))->toBe(1962)->and((int) $invoice->balance)->toBe(0)
        ->and(World::notes()->creditable($invoice))->toMatchArray(['credited' => 1962, 'remaining' => 2398, 'refundable' => 2398]);

    // the rest credited too: all of it went back, and the invoice says refunded
    $rest = World::notes()->issue($invoice, ['lines' => [['description' => 'The rest', 'amount' => 2398]]]);
    expect([$rest->refund_amount, $rest->refunded_amount, $rest->refund_status])->toBe([2398, 2398, CreditNote::REFUND_REFUNDED])
        ->and(FakeGatewayDriver::$refunds[1])->toMatchArray(['amount' => 2398, 'kind' => 'full'])
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and(World::balance('CASH-DEFAULT'))->toBe(0);
});

test('while the queue has not posted a gateway refund yet, it counts as sent and is not asked for twice', function () {
    World::$isSync = false;
    $invoice       = World::invoice([['Widget', 1, 1000, 0]]);
    World::gatewayPayment($invoice, 1000, 'pay_later');

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect([$note->refund_amount, $note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([1000, 0, CreditNote::REFUND_PENDING, 'gateway'])
        ->and($note->refundDue())->toBe(1000)
        ->and(World::notes()->refundOutstanding($note))->toBe(0)
        ->and(World::notes()->creditable($invoice->fresh())['refundable'])->toBe(1000)
        ->and(World::journals('credit_note_refund'))->toBe([]);

    // asked again meanwhile, nothing more is sent
    expect(World::notes()->refund($note)->is($note))->toBeTrue()->and(FakeGatewayDriver::$refunds)->toHaveCount(1);

    // the worker gets to it
    expect(World::deliverRefunds())->toBe(1);
    $note = $note->fresh();
    expect([$note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([1000, CreditNote::REFUND_REFUNDED, 'gateway'])
        ->and(World::journals('credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 1000]])
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and(World::notes()->refundOutstanding($note))->toBe(0);
});

test('a gateway that refuses leaves the refund owed, and trying again pays it once', function () {
    $invoice = World::invoice([['Widget', 1, 1000, 0]]);
    World::gatewayPayment($invoice, 1000);
    FakeGatewayDriver::$refuses = true;

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect($note->refund_status)->toBe(CreditNote::REFUND_FAILED)->and($note->refunded_amount)->toBe(0)->and($note->refund_method)->toBeNull()
        ->and(World::notes()->refundOutstanding($note))->toBe(1000)
        ->and(data_get($note->meta, 'refunds.0'))->toMatchArray(['ok' => false, 'status' => 'failed', 'message' => 'The card was closed.'])
        ->and(World::journals('credit_note_refund'))->toBe([])
        // what the gateway would not take back is not written off by hand
        ->and(Transaction::where('type', 'credit_note_refund')->count())->toBe(0)
        ->and($invoice->fresh()->status)->toBe('paid');

    // a gateway that cannot be reached is a refusal too, and is logged
    FakeGatewayDriver::$refuses = false;
    FakeGatewayDriver::$breaks  = true;
    $note                       = World::notes()->refund($note);
    expect($note->refund_status)->toBe(CreditNote::REFUND_FAILED)
        ->and(data_get($note->meta, 'refunds'))->toHaveCount(2)
        ->and(data_get($note->meta, 'refunds.1'))->toMatchArray(['ok' => false, 'status' => 'failed', 'message' => 'The gateway did not answer.'])
        ->and(World::logged('error'))->toContain('[Ledger] Credit note refund failed at the gateway.');

    FakeGatewayDriver::$breaks = false;
    $note                      = World::notes()->refund($note);
    World::notes()->refund($note->fresh());
    expect($note->fresh()->refund_status)->toBe(CreditNote::REFUND_REFUNDED)->and($note->fresh()->refund_method)->toBe('gateway')
        ->and(FakeGatewayDriver::$refunds)->toHaveCount(1)
        ->and(data_get($note->fresh()->meta, 'refunds'))->toHaveCount(3)
        ->and(World::notes()->refundOutstanding($note->fresh()))->toBe(0)
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('money that went back another way meanwhile is not given back twice', function () {
    $invoice                    = World::invoice([['Widget', 1, 1000, 0]]);
    $gateway                    = World::gatewayPayment($invoice, 1000, 'pay_twice');
    FakeGatewayDriver::$refuses = true;
    $note                       = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect($note->refund_status)->toBe(CreditNote::REFUND_FAILED);

    // somebody refunds the invoice itself, without the note
    FakeGatewayDriver::$refuses = false;
    app(Fleetbase\Ledger\Services\PaymentService::class)->refund($gateway->uuid, new Fleetbase\Ledger\DTO\RefundRequest(gatewayTransactionId: 'pay_twice', amount: 1000, currency: 'SGD', invoiceUuid: $invoice->uuid));
    expect($invoice->fresh()->status)->toBe('refunded')
        ->and(World::journals('gateway_refund'))->toBe([['gateway_refund', 'REFUNDS-DEFAULT', 'CASH-DEFAULT', 1000]])
        ->and(data_get(GatewayTransaction::where('type', 'refund')->where('status', '!=', 'failed')->first()->raw_response, 'credit_note_uuid'))->toBeNull();

    // the note still says what it owes, and trying again finds nothing left on the invoice to give
    $note = World::notes()->refund($note->fresh());
    expect([$note->refunded_amount, $note->refund_status])->toBe([0, CreditNote::REFUND_PENDING])
        ->and(FakeGatewayDriver::$refunds)->toHaveCount(1)
        ->and(Transaction::where('type', 'credit_note_refund')->count())->toBe(0);
});

test('money no gateway took is recorded as given back by hand, and may be kept as credit instead', function () {
    $invoice = World::invoice([['Widget', 2, 1000, 0]]);
    World::invoices()->recordPayment($invoice, 2000, ['payment_method' => 'bank_transfer']);

    $kept = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'refund' => false]);
    expect([$kept->applied_amount, $kept->refund_amount, $kept->unapplied()])->toBe([0, 0, 1000])->and($kept->refund_status)->toBeNull()
        ->and(Transaction::where('type', 'credit_note_refund')->count())->toBe(0)
        // the customer's credit sits in receivables as money owed to them
        ->and(World::balance('AR-DEFAULT'))->toBe(-1000)
        ->and($invoice->fresh()->status)->toBe('paid');

    $back = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect([$back->refund_amount, $back->refunded_amount, $back->refund_method, $back->refund_status])->toBe([1000, 1000, 'manual', CreditNote::REFUND_REFUNDED])
        ->and(data_get($back->meta, 'refunded_by_hand'))->toBe(1000)
        ->and(FakeGatewayDriver::$refunds)->toBe([])
        ->and(World::journals('credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 1000]])
        ->and((int) data_get($invoice->fresh()->meta, 'refunded_amount'))->toBe(1000)
        // half of what was paid went back: it stays paid
        ->and($invoice->fresh()->status)->toBe('paid');

    $paidBack = Transaction::where('type', 'credit_note_refund')->first();
    expect($paidBack->only(['company_uuid', 'description', 'direction', 'status', 'settlement_status', 'payment_method', 'reference', 'currency', 'subject_uuid', 'payee_uuid']))->toBe([
        'company_uuid'   => World::COMPANY, 'description' => "Refund of credit note {$back->number}", 'direction' => 'debit', 'status' => Transaction::STATUS_SUCCESS, 'settlement_status' => Transaction::SETTLEMENT_STATUS_REFUNDED,
        'payment_method' => 'manual', 'reference' => $back->number, 'currency' => 'SGD', 'subject_uuid' => $invoice->uuid, 'payee_uuid' => $invoice->customer_uuid,
    ])
        ->and((int) $paidBack->amount)->toBe(1000)
        ->and($paidBack->meta)->toBe(['origin' => 'credit-note', 'credit_note_uuid' => $back->uuid]);

    // nothing is left to give back, so asking again does nothing
    expect(World::notes()->refund($back)->refunded_amount)->toBe(1000)->and(Transaction::where('type', 'credit_note_refund')->count())->toBe(1);
});

test('all of a hand-paid invoice given back by hand leaves it refunded', function () {
    $invoice = World::invoice([['Widget', 1, 1000, 0]]);
    World::invoices()->recordPayment($invoice, 1000);

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect([$note->refunded_amount, $note->refund_method])->toBe([1000, 'manual'])
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and(collect(World::events(InvoiceStatusChanged::class))->last()->reason)->toBe('credit_note_refund')
        ->and(World::balance('CASH-DEFAULT'))->toBe(0)->and(World::balance('AR-DEFAULT'))->toBe(0)->and(World::balance('REV-DEFAULT'))->toBe(0);
});

test('paid partly through a gateway and partly by hand, each part goes back the way it came', function () {
    $invoice = World::invoice([['Widget', 1, 1000, 0]]);
    World::gatewayPayment($invoice, 600, 'pay_part');
    World::invoices()->recordPayment($invoice->fresh(), 400, ['payment_method' => 'cash']);

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect([$note->refund_amount, $note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([1000, 1000, CreditNote::REFUND_REFUNDED, 'mixed'])
        ->and(FakeGatewayDriver::$refunds)->toBe([['payment' => 'pay_part', 'amount' => 600, 'credit_note' => $note->uuid, 'kind' => 'partial']])
        ->and(data_get($note->meta, 'refunded_by_hand'))->toBe(400)
        ->and(World::journals('credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 600], ['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 400]])
        ->and($invoice->fresh()->status)->toBe('refunded')
        ->and(World::balance('CASH-DEFAULT'))->toBe(0);
});

test('the same split while the queue is behind: the note waits for the gateway part and ends mixed', function () {
    World::$isSync = false;
    $invoice       = World::invoice([['Widget', 1, 1000, 0]]);
    World::gatewayPayment($invoice, 600, 'pay_part');
    World::invoices()->recordPayment($invoice->fresh(), 400, ['payment_method' => 'cash']);

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    expect([$note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([400, CreditNote::REFUND_PENDING, 'mixed'])
        ->and(World::notes()->refundOutstanding($note))->toBe(0);

    World::deliverRefunds();
    expect([$note->fresh()->refunded_amount, $note->fresh()->refund_status, $note->fresh()->refund_method])->toBe([1000, CreditNote::REFUND_REFUNDED, 'mixed'])
        ->and($invoice->fresh()->status)->toBe('refunded');
});

test('a second go that pays by hand what a gateway already part-paid ends mixed', function () {
    $invoice = World::invoice([['Widget', 1, 1000, 0]]);
    World::gatewayPayment($invoice, 600, 'pay_part');
    World::invoices()->recordPayment($invoice->fresh(), 400, ['payment_method' => 'cash']);

    // the first go reaches the gateway only: a note that owes 1000 but was told to stop at the gateway's part
    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'refund' => false]);
    $note->update(['refund_amount' => 600, 'refund_status' => CreditNote::REFUND_PENDING]);
    $note = World::notes()->refund($note);
    expect([$note->refunded_amount, $note->refund_method])->toBe([600, 'gateway']);

    // then the rest is owed too, and no gateway has it
    $note->update(['refund_amount' => 1000]);
    $note = World::notes()->refund($note->fresh());
    expect([$note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([1000, CreditNote::REFUND_REFUNDED, 'mixed']);

    // and the other way round: by hand first, a gateway after
    $second = World::invoice([['Widget', 1, 1000, 0]]);
    World::invoices()->recordPayment($second, 400, ['payment_method' => 'cash']);
    $first = World::notes()->issue($second->fresh(), ['lines' => [['description' => 'Part', 'amount' => 400]]]);
    expect([$first->applied_amount, $first->refund_amount])->toBe([400, 0]);
    $first->update(['refund_amount' => 400, 'refund_status' => CreditNote::REFUND_PENDING, 'applied_amount' => 0]);
    $first = World::notes()->refund($first->fresh());
    expect([$first->refunded_amount, $first->refund_method])->toBe([400, 'manual']);
    World::gatewayPayment($second->fresh(), 600, 'pay_after');
    $first->update(['refund_amount' => 1000]);
    $first = World::notes()->refund($first->fresh());
    expect([$first->refunded_amount, $first->refund_method, $first->refund_status])->toBe([1000, 'mixed', CreditNote::REFUND_REFUNDED]);
});

test('part paid, a credit first takes what is still owed and gives back only the rest', function () {
    $invoice = World::invoice([['Widget', 4, 1000, 0]]);
    World::invoices()->recordPayment($invoice, 3000);
    expect($invoice->fresh()->status)->toBe('partial')
        ->and(World::notes()->creditable($invoice->fresh()))->toMatchArray(['outstanding' => 1000, 'refundable' => 3000]);

    $note = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 2]]]);
    expect([$note->total_amount, $note->applied_amount, $note->refund_amount, $note->refunded_amount])->toBe([2000, 1000, 1000, 1000])
        // what was left is credited and money came in for the rest: paid, from now
        ->and($invoice->fresh()->status)->toBe('paid')->and((int) $invoice->fresh()->balance)->toBe(0)->and($invoice->fresh()->paid_at)->not->toBeNull()
        ->and(World::events(InvoicePaid::class))->toHaveCount(1)
        ->and(World::balance('AR-DEFAULT'))->toBe(0)->and(World::balance('CASH-DEFAULT'))->toBe(2000);
});

test('a credit note as the console reads it', function () {
    $invoice = World::invoice([['Widget', 2, 1000, 9]]);
    World::gatewayPayment($invoice, 2180, 'pay_show');
    FakeGatewayDriver::$data = ['refund_url' => 'https://pay.example.test/refund/1'];
    $note                    = World::notes()->issue($invoice->fresh(), ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'reason' => 'Dented', 'notes' => 'Second box', 'meta' => ['source' => ['type' => 'test', 'number' => 'RET-9']]]);

    $shown = World::notes()->show(CreditNote::where('uuid', $note->uuid)->first());
    expect($shown)->toMatchArray([
        'id'            => $note->public_id, 'uuid' => $note->uuid, 'number' => $note->number, 'status' => 'issued', 'date' => now()->toDateString(), 'currency' => 'SGD',
        'subtotal'      => 1000, 'tax' => 90, 'total_amount' => 1090, 'applied_amount' => 0, 'refund_amount' => 1090, 'refunded_amount' => 1090, 'unapplied_amount' => 0,
        'refund_status' => 'refunded', 'refund_method' => 'gateway', 'reason' => 'Dented', 'notes' => 'Second box', 'source' => ['type' => 'test', 'number' => 'RET-9'], 'is_posted' => true,
        'invoice'       => ['id' => $invoice->public_id, 'uuid' => $invoice->uuid, 'number' => $invoice->number],
    ])
        ->and($shown['id'])->toStartWith('credit_note_')
        ->and($shown['refunds'])->toHaveCount(1)->and($shown['refunds'][0]['refund_url'])->toBe('https://pay.example.test/refund/1')
        ->and($shown['items'])->toBe([['uuid' => $note->items[0]->uuid, 'invoice_item_uuid' => $invoice->items[0]->uuid, 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 1000, 'amount' => 1000, 'tax_rate' => 9.0, 'tax_amount' => 90]])
        ->and($shown['created_at'])->toBe($note->created_at->toIso8601String());

    // a note whose invoice is gone still shows
    World::$capsule->table('ledger_invoices')->where('uuid', $invoice->uuid)->delete();
    expect(World::notes()->show(CreditNote::where('uuid', $note->uuid)->first())['invoice'])->toBeNull();
});

test('until the credit note tables exist, nothing of credit notes is used', function () {
    $invoice = World::invoice([['Widget', 1, 1000, 0]]);
    World::$capsule->getConnection('testing')->getSchemaBuilder()->drop('ledger_credit_notes');
    CreditNote::forgetReady();

    expect(CreditNote::ready())->toBeFalse()
        ->and($invoice->creditApplied())->toBe(0);
    // an invoice is voided, paid and totalled as it always was
    $invoice->calculateTotals();
    expect((int) $invoice->balance)->toBe(1000)
        ->and(World::invoices()->void($invoice)->status)->toBe('void');

    // a database that cannot be asked is not ready either, and is asked again next time
    CreditNote::forgetReady();
    $connection = (new CreditNote())->getConnectionName();
    config()->set('fleetbase.connection.db', 'nowhere');
    expect(CreditNote::ready())->toBeFalse();
    config()->set('fleetbase.connection.db', $connection);
    expect((new Fleetbase\Ledger\Models\Invoice())->creditApplied())->toBe(0);
});
