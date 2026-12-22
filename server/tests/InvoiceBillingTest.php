<?php

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\InvoiceBillingController;
use Fleetbase\Ledger\Models\CreditApplication;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceActivity;
use Fleetbase\Ledger\Notifications\CustomerStatement;
use Fleetbase\Ledger\Notifications\PaymentReceipt;
use Fleetbase\Ledger\Support\OrderBilling;
use Fleetbase\Ledger\Tests\CreditNotes\CreditNoteWorld as World;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

require_once __DIR__ . '/CreditNotes/CreditNoteWorld.php';

if (!function_exists('cache')) {
    function cache(): object
    {
        return Illuminate\Support\Facades\Cache::getFacadeRoot();
    }
}

/*
 * Billing beyond one invoice: delivered orders nobody billed, several orders on one invoice,
 * reminders and statements, receipts, and credit a customer kept.
 */
beforeEach(function () {
    World::boot();
    CreditApplication::forgetReady();
    $schema = Capsule::schema('testing');
    $schema->table('orders', function (Blueprint $table) {
        foreach (['id', 'public_id', 'internal_id', 'company_uuid', 'customer_uuid', 'customer_type', 'payload_uuid', 'purchase_rate_uuid', 'tracking_number_uuid', 'type', 'status', 'meta'] as $column) {
            $table->text($column)->nullable();
        }
    });
    foreach (['places', 'payloads', 'purchase_rates', 'tracking_numbers', 'tracking_statuses'] as $name) {
        $schema->create($name, function (Blueprint $table) {
            $table->string('uuid')->nullable();
            $table->string('owner_uuid')->nullable();
            $table->string('tracking_number')->nullable();
            $table->string('tracking_number_uuid')->nullable();
            $table->string('code')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
    $this->customer = (string) Str::uuid();
    $this->order    = function (string $tracking, int $price = 0, array $more = []) {
        $uuid = (string) Str::uuid();
        Capsule::table('tracking_numbers')->insert(['uuid' => "t-{$tracking}", 'tracking_number' => $tracking]);
        Capsule::table('orders')->insert($more + ['uuid' => $uuid, 'public_id' => "order_{$tracking}", 'company_uuid' => World::COMPANY, 'customer_uuid' => $this->customer, 'customer_type' => 'fleet-ops:contact', 'tracking_number_uuid' => "t-{$tracking}", 'type' => 'transport', 'status' => 'completed', 'meta' => json_encode(['currency' => 'SGD', 'items' => [['name' => 'Delivery', 'price' => $price]]]), 'updated_at' => now()]);

        return $uuid;
    };
    $this->orders  = fn (string ...$uuids) => Order::whereIn('uuid', $uuids)->orderBy('public_id')->get();
    $this->waiting = fn () => OrderBilling::waiting(World::COMPANY)->orderBy('public_id')->pluck('public_id')->all();
});
afterEach(function () {
    CreditApplication::forgetReady();
    World::tearDown();
});

test('delivered orders wait to be billed, except ones that are paid for, billed or not billable', function () {
    $a = ($this->order)('A', 1000);
    ($this->order)('B', 1000, ['status' => 'started']);
    ($this->order)('C', 1000, ['type' => 'storefront']);
    ($this->order)('D', 1000, ['meta' => json_encode(['storefront_id' => 'store_1'])]);
    ($this->order)('E', 1000, ['meta' => json_encode([OrderBilling::NOT_BILLABLE => 'now'])]);
    ($this->order)('F', 1000, ['company_uuid' => 'another']);
    expect(($this->waiting)())->toBe(['order_A']);

    $invoice = World::invoices()->createFromOrders(($this->orders)($a));
    expect(($this->waiting)())->toBe([])
        ->and($invoice->order_uuid)->toBe($a)
        ->and((int) $invoice->total_amount)->toBe(1000)
        ->and($invoice->currency)->toBe('SGD')
        ->and($invoice->status)->toBe('draft')
        ->and($invoice->items->first()->only(['description', 'order_uuid']))->toBe(['description' => 'Delivery', 'order_uuid' => $a])
        ->and(World::journals())->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 1000]]);

    // billed once only, until its invoice is void
    expect(fn () => World::invoices()->createFromOrders(($this->orders)($a)))->toThrow(InvalidArgumentException::class, 'Order A already has an invoice.');
    World::invoices()->void($invoice);
    expect(($this->waiting)())->toBe(['order_A']);
});

test('several orders of one customer go on one invoice, each line under its order', function () {
    $a       = ($this->order)('A', 1000);
    $b       = ($this->order)('B', 500);
    $invoice = World::invoices()->createFromOrders(($this->orders)($a, $b));

    expect($invoice->order_uuid)->toBeNull()
        ->and((int) $invoice->total_amount)->toBe(1500)
        ->and($invoice->items()->orderBy('id')->get()->map->only(['description', 'order_uuid'])->all())->toBe([['description' => 'A: Delivery', 'order_uuid' => $a], ['description' => 'B: Delivery', 'order_uuid' => $b]])
        ->and(($this->waiting)())->toBe([]);

    $c = ($this->order)('C', 100, ['customer_uuid' => 'someone-else']);
    $d = ($this->order)('D', 100);
    $e = ($this->order)('E', 100, ['meta' => json_encode(['currency' => 'USD'])]);
    expect(fn () => World::invoices()->createFromOrders(($this->orders)($c, $d)))->toThrow(InvalidArgumentException::class, 'One invoice can only bill orders of one customer.')
        ->and(fn () => World::invoices()->createFromOrders(($this->orders)($d, $e)))->toThrow(InvalidArgumentException::class, 'One invoice can only bill orders in one currency.')
        ->and(fn () => World::invoices()->createFromOrders([]))->toThrow(InvalidArgumentException::class, 'Pick at least one order to bill.');
});

test('kept credit pays a later invoice of the same customer, once', function () {
    $paid = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);
    World::invoices()->recordPayment($paid, 1000);
    $note = World::notes()->issue($paid->fresh('items'), ['lines' => [['invoice_item_uuid' => $paid->items[0]->uuid, 'quantity' => 1]], 'refund' => false]);
    expect($note->unapplied())->toBe(1000);

    $next = World::invoice([['Widget', 1, 700, 0]], ['customer_uuid' => $this->customer]);
    expect(World::notes()->keptFor($next))->toBe(['available' => 1000, 'usable' => 700, 'used' => 0, 'currency' => 'SGD'])
        // somebody else's credit is not theirs, and neither is another currency's
        ->and(World::notes()->keptFor(World::invoice())['available'])->toBe(0)
        ->and(World::notes()->keptFor(World::invoice([['X', 1, 5, 0]], ['customer_uuid' => $this->customer, 'currency' => 'USD']))['available'])->toBe(0);

    $next = World::notes()->useKept($next, 200);
    expect((int) $next->balance)->toBe(500)->and($next->status)->toBe('sent')->and($note->fresh()->unapplied())->toBe(800);

    // what credit already paid is not taken off again by a credit note
    expect(World::notes()->creditable($next->fresh())['outstanding'])->toBe(500);

    $next = World::notes()->useKept($next);
    expect((int) $next->balance)->toBe(0)->and($next->status)->toBe('paid')->and((int) $next->amount_paid)->toBe(0)->and($note->fresh()->unapplied())->toBe(300)
        ->and(InvoiceActivity::where('invoice_uuid', $next->uuid)->where('event', 'credit_used')->count())->toBe(2)
        ->and(World::balance('AR-DEFAULT', World::COMPANY))->toBe((int) Invoice::where('customer_uuid', '!=', '')->sum('balance') - 300);
    expect(fn () => World::notes()->useKept($next))->toThrow(InvalidArgumentException::class, "Invoice {$next->number} is not waiting for a payment.");

    // voiding gives it back
    $third = World::notes()->useKept(World::invoice([['Widget', 1, 900, 0]], ['customer_uuid' => $this->customer]));
    expect((int) $third->balance)->toBe(600)->and($note->fresh()->unapplied())->toBe(0);
    World::invoices()->void($third);
    expect($note->fresh()->unapplied())->toBe(300);
});

test('customers get receipts, reminders and statements', function () {
    Illuminate\Container\Container::getInstance()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, Notification::fake());
    $controller = new InvoiceBillingController(World::invoices());
    $invoice    = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);

    expect(World::json($controller->sendReceipt($invoice->uuid, World::request(['to' => 'a@b.test']))))->toBe(['errors' => ["Nothing has been paid on invoice {$invoice->number} yet."]]);
    World::invoices()->recordPayment($invoice, 400);
    expect(World::json($controller->sendReceipt($invoice->uuid, World::request(['to' => 'a@b.test']))))->toBe(['sent_to' => 'a@b.test'])
        ->and(World::json($controller->sendStatement(World::request(['customer' => $this->customer, 'to' => 'a@b.test']))))->toBe(['sent_to' => 'a@b.test'])
        ->and(World::json($controller->sendStatement(World::request(['customer' => 'nobody', 'to' => 'a@b.test']))))->toBe(['errors' => ['This customer owes nothing right now.']]);
    Notification::assertSentOnDemand(PaymentReceipt::class);
    Notification::assertSentOnDemand(CustomerStatement::class);

    $void   = World::invoices()->void(World::invoice());
    $answer = World::json($controller->sendSeveral(World::request(['ids' => [$invoice->uuid, $void->uuid]])));
    expect(array_column($answer['failed'], 'number'))->toContain($void->number);
});

test('what each customer owes is told by how late it is', function () {
    World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer, 'due_date' => now()->addDays(3)]);
    World::invoice([['Widget', 1, 300, 0]], ['customer_uuid' => $this->customer, 'due_date' => now()->subDays(10)]);
    World::invoice([['Widget', 1, 200, 0]], ['customer_uuid' => $this->customer, 'due_date' => now()->subDays(45)]);
    World::invoice([['Widget', 1, 100, 0]], ['customer_uuid' => $this->customer, 'due_date' => now()->subDays(200)]);
    World::invoice([['Widget', 1, 50, 0]], ['customer_uuid' => $this->customer, 'currency' => 'USD']);
    $rows = World::json((new InvoiceBillingController(World::invoices()))->aging())['customers'];
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['currency' => 'SGD', 'count' => 4, 'not_due' => 1000, 'late_30' => 300, 'late_60' => 200, 'late_over' => 100, 'total' => 1600])
        ->and($rows[1])->toMatchArray(['currency' => 'USD', 'total' => 50]);
});

test('saved charges are kept as given', function () {
    $controller = new InvoiceBillingController(World::invoices());
    $saved      = World::json($controller->saveCharges(World::request(['charges' => [['description' => ' Waiting time ', 'unit_price' => 2500, 'tax_rate' => 9]]])))['charges'];
    expect($saved[0])->toMatchArray(['description' => 'Waiting time', 'unit_price' => 2500, 'tax_rate' => 9]);
});

test('whoever may not do it is told so', function () {
    World::actAs('user', [], ['ledger create-from-order invoice', 'ledger send invoice', 'ledger render-pdf invoice', 'ledger record-payment invoice', 'ledger view invoice', 'ledger list invoice', 'ledger create invoice']);
    $controller = new InvoiceBillingController(World::invoices());
    $request    = World::request();
    foreach ([$controller->ordersToBill($request), $controller->billOrders($request), $controller->notBillable($request), $controller->sendSeveral($request), $controller->pdfSeveral($request), $controller->sendStatement($request), $controller->sendReceipt('x', $request), $controller->keptCredit('x', World::notes()), $controller->useCredit('x', $request, World::notes()), $controller->aging(), $controller->savedCharges(), $controller->saveCharges($request)] as $answer) {
        expect($answer->getStatusCode())->toBe(403);
    }
});

/* Laravel's report() is not in the harness: what was reported is kept for the test to read. */
if (!function_exists('report')) {
    function report($exception): void
    {
        $GLOBALS['ledger_reported'][] = $exception;
    }
}

// The views are Laravel's: a test only has to know which one was asked for, and for which invoice.
if (!function_exists('Fleetbase\Ledger\Support\view')) {
    eval('namespace Fleetbase\Ledger\Support; function view($name, $data = []) { return new class($name . " " . ($data["number"] ?? "")) { public function __construct(private string $html) {} public function render() { return $this->html; } }; }');
}

/** Stands in for the PDF writer: each file says which page it was made from. */
function billingPdfWriter(): object
{
    $writer = new class {
        public string $html = '';

        public function loadHTML(string $html, ?string $encoding = null): static
        {
            $copy       = clone $this;
            $copy->html = $html;

            return $copy;
        }

        public function setPaper($paper): static
        {
            return $this;
        }

        public function output(): string
        {
            return "PDF of {$this->html}";
        }
    };
    Illuminate\Container\Container::getInstance()->instance('dompdf.wrapper', $writer);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('dompdf.wrapper');

    return $writer;
}

/** An invoice service whose emails and drafts break the way a mail server or a database can. */
function brokenInvoices(): Fleetbase\Ledger\Services\InvoiceService
{
    return new class(Illuminate\Container\Container::getInstance()->make(Fleetbase\Ledger\Services\LedgerService::class)) extends Fleetbase\Ledger\Services\InvoiceService {
        public function send(Invoice $invoice, array $email = []): Invoice
        {
            throw new RuntimeException('The mail server is down.');
        }

        public function sendReceipt(Invoice $invoice, ?string $to = null, $payment = null, ?string $userUuid = null): string
        {
            throw new RuntimeException('The mail server is down.');
        }

        public function createFromOrders(iterable $orders): Invoice
        {
            throw new RuntimeException('The database went away.');
        }
    };
}

test('the orders to bill come with their lines and the time they were delivered, and are found by number, customer or address', function () {
    $schema = Capsule::schema('testing');
    $schema->create('vendors', function (Blueprint $table) {
        $table->string('uuid')->nullable();
        $table->string('name')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('entities', function (Blueprint $table) {
        $table->string('uuid')->nullable();
        $table->string('payload_uuid')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('waypoints', function (Blueprint $table) {
        $table->string('uuid')->nullable();
        $table->string('payload_uuid')->nullable();
        $table->string('place_uuid')->nullable();
        $table->integer('order')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->table('payloads', fn (Blueprint $table) => $table->string('dropoff_uuid')->nullable());
    $schema->table('places', function (Blueprint $table) {
        $table->string('name')->nullable();
        $table->string('street1')->nullable();
    });
    Capsule::table('contacts')->insert(['uuid' => $this->customer, 'name' => 'Ada Ng', 'email' => 'ada@example.test']);
    // the type a contact customer is kept under, as the search asks for it
    $contact = (new Fleetbase\FleetOps\Models\Contact())->getMorphClass();
    Capsule::table('places')->insert(['uuid' => 'place-1', 'name' => 'North dock', 'street1' => '12 Harbour Road']);
    Capsule::table('payloads')->insert(['uuid' => 'payload-1', 'dropoff_uuid' => 'place-1']);

    $a = ($this->order)('A', 1000, ['internal_id' => 'INT-7', 'payload_uuid' => 'payload-1', 'customer_type' => $contact, 'updated_at' => now()->subDay()]);
    $b = ($this->order)('B', 250, ['customer_uuid' => 'someone-else', 'customer_type' => $contact]);
    Capsule::table('tracking_statuses')->insert(['uuid' => 'status-1', 'tracking_number_uuid' => 't-A', 'code' => 'COMPLETED', 'created_at' => '2026-12-01 10:00:00']);

    $controller = new InvoiceBillingController(World::invoices());
    $answer     = World::json($controller->ordersToBill(World::request([], 'GET')));
    expect($answer['total'])->toBe(2)
        ->and(array_column($answer['orders'], 'id'))->toBe([$b, $a])
        ->and($answer['orders'][1])->toMatchArray(['public_id' => 'order_A', 'label' => 'A', 'customer_uuid' => $this->customer, 'customer_name' => 'Ada Ng', 'delivered_at' => '2026-12-01T10:00:00+00:00', 'amount' => 1000, 'currency' => 'SGD'])
        ->and($answer['orders'][1]['lines'][0]['description'])->toBe('Delivery')
        ->and($answer['orders'][0]['delivered_at'])->toBe(Order::find($b)->updated_at->toIso8601String());

    $found = fn (string $query) => array_column(World::json($controller->ordersToBill(World::request(['query' => $query], 'GET')))['orders'], 'public_id');
    expect($found('order'))->toBe(['order_B', 'order_A'])
        ->and($found('INT-7'))->toBe(['order_A'])
        ->and($found('Ada'))->toBe(['order_A'])
        ->and($found('Harbour'))->toBe(['order_A'])
        ->and($found('North dock'))->toBe(['order_A'])
        ->and($found('100%'))->toBe([])
        ->and(World::json($controller->ordersToBill(World::request(['customer' => 'someone-else', 'limit' => 1], 'GET')))['orders'])->toHaveCount(1);
});

test('orders are billed one invoice each, or together, and what could not be billed says why', function () {
    $controller = new InvoiceBillingController(World::invoices());
    $a          = ($this->order)('A', 1000);
    $b          = ($this->order)('B', 500);

    $answer = World::json($controller->billOrders(World::request(['orders' => [$a, $b, $a, 'not-an-order']])));
    expect($answer['invoices'])->toHaveCount(2)
        ->and($answer['failed'])->toBe([])
        ->and($answer['skipped'])->toBe(1)
        ->and(Invoice::whereIn('uuid', array_column($answer['invoices'], 'id'))->pluck('order_uuid')->sort()->values()->all())->toBe(collect([$a, $b])->sort()->values()->all());

    $refused = $controller->billOrders(World::request(['orders' => [$a]]));
    expect($refused->getStatusCode())->toBe(422)
        ->and(World::json($refused)['errors'])->toBe(['These orders were billed already, or are not delivered yet.']);

    $c        = ($this->order)('C', 100);
    $d        = ($this->order)('D', 100, ['customer_uuid' => 'someone-else']);
    $together = $controller->billOrders(World::request(['orders' => [$c, $d], 'together' => true]));
    expect($together->getStatusCode())->toBe(422)
        ->and(World::json($together)['errors'])->toBe(['One invoice can only bill orders of one customer.']);

    $made = World::json($controller->billOrders(World::request(['orders' => [$c], 'together' => true])));
    expect($made['invoices'])->toHaveCount(1)->and(Invoice::where('uuid', $made['invoices'][0]['id'])->value('order_uuid'))->toBe($c);

    // one the database would not take is reported, and the others are still made
    $GLOBALS['ledger_reported'] = [];
    $broken                     = (new InvoiceBillingController(brokenInvoices()))->billOrders(World::request(['orders' => [$d]]));
    expect($broken->getStatusCode())->toBe(422)
        ->and(World::json($broken)['errors'])->toBe(['No invoice was made. Try again.'])
        ->and($GLOBALS['ledger_reported'])->toHaveCount(1);
});

test('an order kept out of billing waits no more, until it is put back', function () {
    $controller = new InvoiceBillingController(World::invoices());
    $a          = ($this->order)('A', 1000, ['meta' => json_encode(['currency' => 'SGD', 'note' => 'keep'])]);

    expect(World::json($controller->notBillable(World::request(['order' => $a]))))->toBe(['ok' => true])
        ->and(($this->waiting)())->toBe([])
        ->and(Order::find($a)->meta)->toHaveKeys(['note', OrderBilling::NOT_BILLABLE]);

    $controller->notBillable(World::request(['order' => $a, 'is_billable' => true]));
    expect(($this->waiting)())->toBe(['order_A'])
        ->and(Order::find($a)->meta)->toBe(['currency' => 'SGD', 'note' => 'keep']);
});

/** A contact brings its custom fields along. */
function contactCustomFields(): void
{
    foreach (['custom_fields', 'custom_field_values'] as $name) {
        Capsule::schema('testing')->create($name, function (Blueprint $table) {
            $table->string('uuid')->nullable();
            $table->string('subject_uuid')->nullable();
            $table->string('subject_type')->nullable();
            $table->string('custom_field_uuid')->nullable();
            $table->text('value')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
}

test('several invoices are emailed at once, and one the mail server refuses is named', function () {
    Illuminate\Container\Container::getInstance()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, Notification::fake());
    contactCustomFields();
    Capsule::table('contacts')->insert(['uuid' => $this->customer, 'name' => 'Ada Ng', 'email' => 'ada@example.test']);
    $invoice = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);

    $answer = World::json((new InvoiceBillingController(World::invoices()))->sendSeveral(World::request(['ids' => [$invoice->public_id]])));
    expect($answer['sent'])->toBe([['id' => $invoice->uuid, 'number' => $invoice->number, 'customer' => 'Ada Ng']])
        ->and($answer['failed'])->toBe([]);

    $GLOBALS['ledger_reported'] = [];
    $answer                     = World::json((new InvoiceBillingController(brokenInvoices()))->sendSeveral(World::request(['ids' => [$invoice->uuid]])));
    expect($answer['sent'])->toBe([])
        ->and($answer['failed'])->toBe([['id' => $invoice->uuid, 'number' => $invoice->number, 'error' => 'The mail server did not take it.']])
        ->and($GLOBALS['ledger_reported'])->toHaveCount(1);
});

test('several invoices come as PDFs in one zip, two with one number both kept', function () {
    billingPdfWriter();
    Capsule::schema('testing')->create('companies', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('name')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $controller = new InvoiceBillingController(World::invoices());
    $one        = World::invoice();
    $two        = World::invoice();
    // a number is unique, but one invoice may be numbered what another without a number is called
    Invoice::where('uuid', $two->uuid)->update(['number' => '']);
    Invoice::where('uuid', $one->uuid)->update(['number' => $two->public_id]);
    $one->refresh();

    $missing = $controller->pdfSeveral(World::request(['ids' => ['nothing']]));
    expect($missing->getStatusCode())->toBe(404)
        ->and(World::json($missing)['errors'])->toBe(['None of these invoices were found.']);

    $response = $controller->pdfSeveral(World::request(['ids' => [$one->uuid, $two->uuid]]));
    $zip      = new ZipArchive();
    $zip->open($response->getFile()->getPathname());
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    expect($response->headers->get('Content-Disposition'))->toContain('invoices.zip')
        ->and($names)->toBe(["invoice-{$one->number}.pdf", "invoice-{$one->number}-2.pdf"])
        ->and($zip->getFromIndex(0))->toBe("PDF of ledger::pdf.invoice {$one->number}");
    $zip->close();
    unlink($response->getFile()->getPathname());
});

test('kept credit is shown for an invoice and used on it, and a refusal is told', function () {
    $controller = new InvoiceBillingController(World::invoices());
    $paid       = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);
    World::invoices()->recordPayment($paid, 1000);
    World::notes()->issue($paid->fresh('items'), ['lines' => [['invoice_item_uuid' => $paid->items[0]->uuid, 'quantity' => 1]], 'refund' => false]);
    $next = World::invoice([['Widget', 1, 700, 0]], ['customer_uuid' => $this->customer]);

    expect(World::json($controller->keptCredit($next->public_id, World::notes())))->toBe(['available' => 1000, 'usable' => 700, 'used' => 0, 'currency' => 'SGD'])
        ->and(World::json($controller->useCredit($next->uuid, World::request(['amount' => 200]), World::notes())))->toMatchArray(['status' => 'sent', 'balance' => 500, 'used' => 200])
        ->and(World::json($controller->useCredit($next->uuid, World::request(), World::notes())))->toMatchArray(['status' => 'paid', 'balance' => 0]);

    $refused = $controller->useCredit($next->uuid, World::request(), World::notes());
    expect($refused->getStatusCode())->toBe(422)
        ->and(World::json($refused)['errors'])->toBe(["Invoice {$next->number} is not waiting for a payment."]);
});

test('saved charges are read back as they were kept', function () {
    $controller = new InvoiceBillingController(World::invoices());
    expect(World::json($controller->savedCharges()))->toBe(['charges' => []]);

    World::setting(InvoiceBillingController::CHARGES, ['first' => ['id' => 'c1', 'description' => 'Waiting time', 'unit_price' => 2500]]);
    expect(World::json($controller->savedCharges()))->toBe(['charges' => [['id' => 'c1', 'description' => 'Waiting time', 'unit_price' => 2500]]]);
});

test('a receipt the mail server does not take is reported, and the answer says so', function () {
    $invoice = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);
    World::invoices()->recordPayment($invoice, 400);

    $GLOBALS['ledger_reported'] = [];
    $answer                     = (new InvoiceBillingController(brokenInvoices()))->sendReceipt($invoice->uuid, World::request(['to' => 'a@b.test']));
    expect($answer->getStatusCode())->toBe(502)
        ->and(World::json($answer)['errors'])->toBe(['The email was not sent: the mail server did not take it.'])
        ->and($GLOBALS['ledger_reported'])->toHaveCount(1);
});

test('kept credit: none without a customer or without the table, none left is told, and what was used names its credit note', function () {
    $paid = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);
    World::invoices()->recordPayment($paid, 1000);
    $note = World::notes()->issue($paid->fresh('items'), ['lines' => [['invoice_item_uuid' => $paid->items[0]->uuid, 'quantity' => 1]], 'refund' => false]);
    World::notes()->useKept(World::invoice([['Widget', 1, 400, 0]], ['customer_uuid' => $this->customer]));

    expect(CreditApplication::first()->creditNote->uuid)->toBe($note->uuid)
        ->and(World::notes()->keptFor(World::invoice([['X', 1, 5, 0]], ['customer_uuid' => null]))['available'])->toBe(0)
        ->and(fn () => World::notes()->useKept(World::invoice([['X', 1, 5, 0]])))->toThrow(InvalidArgumentException::class, 'This customer has no credit left to use.');

    // a database that cannot be asked has no table yet
    $elsewhere = new class extends CreditApplication {
        public function getConnectionName()
        {
            return 'not-configured';
        }
    };
    CreditApplication::forgetReady();
    expect($elsewhere::ready())->toBeFalse();
    CreditApplication::forgetReady();
});

test('a customer without an email address gets no receipt or statement, and can be given the one an invoice went to', function () {
    Illuminate\Container\Container::getInstance()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, Notification::fake());
    contactCustomFields();
    Capsule::table('contacts')->insert(['uuid' => $this->customer, 'name' => 'Ada Ng']);
    $invoice = World::invoice([['Widget', 1, 1000, 0]], ['customer_uuid' => $this->customer]);
    World::invoices()->recordPayment($invoice, 400);

    expect(fn () => World::invoices()->sendReceipt($invoice->fresh()))->toThrow(InvalidArgumentException::class, 'This customer has no email address to send a receipt to.')
        ->and(fn () => World::invoices()->sendStatement(collect([$invoice->fresh()])))->toThrow(InvalidArgumentException::class, 'This customer has no email address to send a statement to.');

    // the contact keeps no activity log here
    $config = Illuminate\Container\Container::getInstance()->make('config');
    $config->set('activitylog.enabled', false);
    Illuminate\Container\Container::getInstance()->instance(Illuminate\Contracts\Config\Repository::class, $config);
    World::invoices()->send($invoice->fresh(), ['to' => 'ada@example.test', 'save_email' => true]);
    expect(Capsule::table('contacts')->where('uuid', $this->customer)->value('email'))->toBe('ada@example.test')
        ->and(World::invoices()->sendReceipt($invoice->fresh()))->toBe('ada@example.test');
});
