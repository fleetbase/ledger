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
