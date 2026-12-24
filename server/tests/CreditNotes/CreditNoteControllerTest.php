<?php

use Fleetbase\Ledger\Http\Controllers\Internal\v1\CreditNoteController;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Support\Permissions;
use Fleetbase\Ledger\Tests\CreditNotes\CreditNoteWorld as World;
use Fleetbase\Ledger\Tests\CreditNotes\FakeGatewayDriver;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/*
 * The credit note endpoints, and the permission they ask for: a credit note is part of its invoice,
 * so whoever may refund an invoice may issue one.
 */
beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

const NO_REFUND_PERMISSION = 'You do not have permission to refund invoices in Ledger. An administrator can give it to you in IAM.';

test('an invoice lists its credit notes, newest first, with what can still be credited', function () {
    $invoice = World::invoice([['Widget', 3, 1000, 0]]);
    $other   = World::invoice([['Other', 1, 500, 0]]);
    $first   = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);
    $second  = World::notes()->issue($invoice, ['lines' => [['description' => 'Goodwill', 'amount' => 250]]]);
    World::notes()->issue($other, ['lines' => [['description' => 'Not this one', 'amount' => 5]]]);

    foreach ([$invoice->uuid, $invoice->public_id] as $id) {
        $found = World::json((new CreditNoteController())->forInvoice($id, World::notes()));
        expect(array_column($found['credit_notes'], 'number'))->toBe([$second->number, $first->number])
            ->and($found['credit_notes'][0]['items'][0]['description'])->toBe('Goodwill')
            ->and($found['creditable'])->toMatchArray(['total' => 3000, 'credited' => 1250, 'remaining' => 1750, 'outstanding' => 1750, 'refusal' => null])
            ->and($found['can_issue'])->toBeTrue()
            ->and($found['is_ready'])->toBeTrue();
    }

    // somebody who may not refund is told why, and still reads them
    World::actAs('user', ['ledger view invoice'], ['ledger refund invoice']);
    expect(World::json((new CreditNoteController())->forInvoice($invoice->uuid, World::notes()))['can_issue'])->toBe(NO_REFUND_PERMISSION);

    // another company's invoice is not there
    session(['company' => 'another-company']);
    expect(fn () => (new CreditNoteController())->forInvoice($invoice->uuid, World::notes()))->toThrow(ModelNotFoundException::class);
});

test('before the migration has run, an invoice has no credit notes and nothing can be issued', function () {
    $invoice = World::invoice();
    World::$capsule->getConnection('testing')->getSchemaBuilder()->drop('ledger_credit_notes');
    CreditNote::forgetReady();

    expect(World::json((new CreditNoteController())->forInvoice($invoice->uuid, World::notes())))->toBe(['credit_notes' => [], 'creditable' => null, 'is_ready' => false]);

    $response = (new CreditNoteController())->issue($invoice->uuid, World::request(['lines' => [['description' => 'Any', 'amount' => 1]]]), World::notes());
    expect($response->getStatusCode())->toBe(422)
        ->and(World::json($response))->toBe(['errors' => ['Credit notes are not set up on this server yet. Run Ledger’s migrations first.']]);
});

test('a credit note is found by its uuid, its public id or its number, within the company', function () {
    $invoice = World::invoice();
    $note    = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'reason' => 'Short']);

    foreach ([$note->uuid, $note->public_id, $note->number] as $id) {
        expect(World::json((new CreditNoteController())->show($id, World::notes()))['credit_note'])->toMatchArray(['uuid' => $note->uuid, 'number' => $note->number, 'reason' => 'Short', 'total_amount' => 1000]);
    }

    session(['company' => 'another-company']);
    expect(fn () => (new CreditNoteController())->show($note->uuid, World::notes()))->toThrow(ModelNotFoundException::class);
});

test('issuing takes the lines, the reason and whether to refund, and nothing else from the request', function () {
    $invoice = World::invoice([['Widget', 2, 1000, 9]]);
    World::invoices()->recordPayment($invoice, 2180, ['payment_method' => 'cash']);
    $line = $invoice->items[0]->uuid;

    $request  = World::request([
        // a price or tax a caller makes up is not taken: the line's own are
        'lines'      => [['invoice_item_uuid' => $line, 'quantity' => 1, 'unit_price' => 1, 'tax_amount' => 1, 'meta' => ['x' => 1]], ['description' => 'Goodwill', 'amount' => 100, 'tax_rate' => 9]],
        'reason'     => 'Dented',
        'notes'      => 'Seen by Pat',
        'number'     => 'CN-MINE',
        'source_key' => 'mine',
    ]);
    $response = (new CreditNoteController())->issue($invoice->public_id, $request, World::notes());
    $note     = World::json($response)['credit_note'];

    expect($response->getStatusCode())->toBe(200)
        ->and($note)->toMatchArray(['subtotal' => 1100, 'tax' => 99, 'total_amount' => 1199, 'reason' => 'Dented', 'notes' => 'Seen by Pat', 'refund_amount' => 1199, 'refunded_amount' => 1199, 'refund_method' => 'manual', 'refund_status' => 'refunded'])
        ->and($note['number'])->not->toBe('CN-MINE')
        ->and(array_map(fn ($item) => [$item['description'], $item['quantity'], $item['unit_price'], $item['amount'], $item['tax_amount']], $note['items']))->toBe([['Widget', 1, 1000, 1000, 90], ['Goodwill', 1, 100, 100, 9]])
        ->and(CreditNote::where('uuid', $note['uuid'])->first()->source_key)->toBeNull()
        ->and(CreditNote::where('uuid', $note['uuid'])->first()->items[0]->meta)->toBe([])
        ->and($request->rules)->toBe([
            'lines'                     => 'required|array|min:1',
            'lines.*.invoice_item_uuid' => 'nullable|string',
            'lines.*.quantity'          => 'nullable|integer|min:0',
            'lines.*.description'       => 'nullable|string|max:500',
            'lines.*.amount'            => 'nullable|integer',
            'lines.*.tax_rate'          => 'nullable|numeric|min:0|max:100',
            'reason'                    => 'nullable|string|max:500',
            'notes'                     => 'nullable|string|max:2000',
            'refund'                    => 'nullable|boolean',
        ]);

    // the other unit with its tax is more than the invoice has left after the goodwill
    $over = (new CreditNoteController())->issue($invoice->uuid, World::request(['lines' => [['invoice_item_uuid' => $line, 'quantity' => 1]]]), World::notes());
    expect($over->getStatusCode())->toBe(422)
        ->and(World::json($over))->toBe(['errors' => ["Only 981 of invoice {$invoice->number} is left to credit, in its smallest currency unit, and this would credit 1090."]]);

    // asked not to refund, the rest is kept as the customer's credit
    $kept = World::json((new CreditNoteController())->issue($invoice->uuid, World::request(['lines' => [['description' => 'The rest', 'amount' => 981]], 'refund' => false]), World::notes()))['credit_note'];
    expect($kept)->toMatchArray(['total_amount' => 981, 'refund_amount' => 0, 'unapplied_amount' => 981, 'refund_status' => null]);

    // what the service refuses comes back as a sentence
    $refused = (new CreditNoteController())->issue($invoice->uuid, World::request(['lines' => [['invoice_item_uuid' => $line, 'quantity' => 1]]]), World::notes());
    expect($refused->getStatusCode())->toBe(422)
        ->and(World::json($refused))->toBe(['errors' => ["Invoice {$invoice->number} is credited in full already."]]);

    // and another company's invoice is not there to credit
    session(['company' => 'another-company']);
    expect(fn () => (new CreditNoteController())->issue($invoice->uuid, World::request(['lines' => [['description' => 'x', 'amount' => 1]]]), World::notes()))->toThrow(ModelNotFoundException::class);
});

test('issuing and retrying a refund need the permission to refund invoices', function () {
    $invoice = World::invoice([['Widget', 2, 1000, 0]]);
    World::gatewayPayment($invoice, 2000, 'pay_perm');
    $ask = fn () => World::request(['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]]]);

    World::actAs('user', ['ledger view invoice'], ['ledger refund invoice']);
    $response = (new CreditNoteController())->issue($invoice->uuid, $ask(), World::notes());
    expect($response->getStatusCode())->toBe(403)
        ->and(World::json($response))->toBe(['errors' => [NO_REFUND_PERMISSION]])
        ->and(CreditNote::count())->toBe(0);

    // with it, the note is issued; the gateway refuses, so the refund stays owed
    FakeGatewayDriver::$refuses = true;
    $user                       = World::actAs('user', ['ledger refund invoice']);
    $note                       = World::json((new CreditNoteController())->issue($invoice->uuid, $ask(), World::notes()))['credit_note'];
    expect($note)->toMatchArray(['refund_status' => 'failed', 'refund_amount' => 1000, 'refunded_amount' => 0])
        ->and(CreditNote::where('uuid', $note['uuid'])->value('created_by_uuid'))->toBe($user->uuid);

    // trying again is refused to who may not refund
    FakeGatewayDriver::$refuses = false;
    World::actAs('user', ['ledger view invoice']);
    $response = (new CreditNoteController())->retryRefund($note['uuid'], World::notes());
    expect($response->getStatusCode())->toBe(403)->and(World::json($response))->toBe(['errors' => [NO_REFUND_PERMISSION]])
        ->and(FakeGatewayDriver::$refunds)->toBe([]);

    // and pays it back for who may, found by its number
    World::actAs('user', ['ledger * invoice']);
    $again = World::json((new CreditNoteController())->retryRefund($note['number'], World::notes()))['credit_note'];
    expect($again)->toMatchArray(['refund_status' => 'refunded', 'refunded_amount' => 1000, 'refund_method' => 'gateway'])
        ->and($again['refunds'])->toHaveCount(2)
        ->and(FakeGatewayDriver::$refunds)->toHaveCount(1);

    // once nothing is left to refund, there is nothing to try
    $response = (new CreditNoteController())->retryRefund($note['uuid'], World::notes());
    expect($response->getStatusCode())->toBe(422)->and(World::json($response))->toBe(['errors' => ["{$note['number']} has nothing left to refund."]])
        ->and(FakeGatewayDriver::$refunds)->toHaveCount(1);
});

test('permissions: administrators and the system may; a user needs the permission once it is installed', function () {
    // nobody behind it: a job or a command
    World::actAs(null);
    expect(Permissions::refusal('refund'))->toBeNull();

    World::actAs('admin', [], ['ledger refund invoice']);
    expect(Permissions::refusal('refund'))->toBeNull();

    // a user, while the permission is not installed at all
    World::actAs('user');
    expect(Permissions::refusal('void'))->toBeNull();

    // installed, and not held
    World::actAs('user', ['ledger view invoice'], ['ledger refund invoice', 'ledger create invoice']);
    expect(Permissions::refusal('refund'))->toBe(NO_REFUND_PERMISSION)
        ->and(Permissions::refusal('create'))->toBe('You do not have permission to create invoices in Ledger. An administrator can give it to you in IAM.')
        ->and(Permissions::refusal('view'))->toBeNull();

    // held by name, for the whole resource, or for all of Ledger
    foreach (['ledger refund invoice', 'ledger * invoice', 'ledger *'] as $held) {
        World::actAs('user', [$held], ['ledger refund invoice']);
        expect(Permissions::refusal('refund'))->toBeNull();
    }

    // names with dashes read as words
    World::actAs('user', [], ['ledger send-refund-uri credit-note']);
    expect(Permissions::refusal('send-refund-uri', 'credit-note'))->toBe('You do not have permission to send refund uri credit notes in Ledger. An administrator can give it to you in IAM.');
});

// The views are Laravel's: a test only has to know which one was asked for, and with what.
if (!function_exists('Fleetbase\Ledger\Support\view')) {
    eval('namespace Fleetbase\Ledger\Support; function view($name, $data = []) { return new class($name . " " . ($data["number"] ?? "")) { public function __construct(private string $html) {} public function render() { return $this->html; } }; }');
}

test('a credit note comes as a PDF on its invoice\'s page, for whoever may see invoices', function () {
    Illuminate\Database\Capsule\Manager::schema('testing')->create('companies', function (Illuminate\Database\Schema\Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('name')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $writer = new class {
        public string $html = '';

        public function loadHTML(string $html, ?string $encoding = null): static
        {
            $this->html = $html;

            return $this;
        }

        public function setPaper($paper): static
        {
            return $this;
        }

        public function download(string $filename): Illuminate\Http\Response
        {
            return new Illuminate\Http\Response('PDF', 200, ['Content-Disposition' => 'attachment; filename="' . $filename . '"']);
        }
    };
    Illuminate\Container\Container::getInstance()->instance('dompdf.wrapper', $writer);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('dompdf.wrapper');

    // a currency the money library does not know is still written out
    $invoice = World::invoice([['Widget', 2, 1000, 9]], ['currency' => 'ZZZ']);
    $note    = World::notes()->issue($invoice, ['lines' => [['invoice_item_uuid' => $invoice->items[0]->uuid, 'quantity' => 1]], 'reason' => 'Damaged']);
    $page    = Fleetbase\Ledger\Support\InvoicePdf::page($invoice);

    $response = (new CreditNoteController())->pdf($note->number);
    expect($response->headers->get('Content-Disposition'))->toContain("credit-note-{$note->number}.pdf")
        ->and($writer->html)->toBe("ledger::pdf.invoice {$note->number}")
        ->and($page['subtotal'])->toBe('ZZZ 20.00');

    World::actAs('user', [], ['ledger view invoice']);
    expect((new CreditNoteController())->pdf($note->number)->getStatusCode())->toBe(403);
});
