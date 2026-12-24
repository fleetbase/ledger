<?php

use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Support\Pallet\Extension;
use Fleetbase\Ledger\Support\Pallet\OrderInvoices;
use Fleetbase\Ledger\Support\Pallet\OrderView;
use Fleetbase\Models\Setting;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Packing;
use Fleetbase\Pallet\Support\Picking;
use Fleetbase\Pallet\Support\SalesReturns;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\Shipping;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Pallet sales orders in Ledger: the invoice an order gets when it ships, the credit note a return
 * gets when Pallet credits it, and Pallet left alone when Ledger is not there. Runs where Pallet is
 * installed beside Ledger, on Pallet's test case; skipped in Ledger's own suite.
 */
beforeEach(function () {
    if (!class_exists(SalesOrder::class) || !function_exists('peopleTables')) {
        $this->markTestSkipped('Pallet is not installed.');
    }
    require_once __DIR__ . '/LedgerPalletWorld.php';
    Mail::fake();
    Notification::fake();
    ledgerPalletWorld();
    Extensions::forget();
    Extension::register();
    // what an extension swallows is reported: kept here so a test fails on it
    $this->reported = [];
    app(Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (Throwable $e) {
        $this->reported[] = $e;

        return false;
    });
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Ship DC', 'code' => 'S' . Str::random(6), 'status' => 'active']);
    $this->bin       = fn (string $name) => BinLocation::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_number' => $name, 'barcode' => "BIN-{$name}-" . Str::random(4)]);
    // an order of one product at 10.00 with 9% tax, picked and packed
    $this->packed = function (int $units = 6, array $more = [], array $line = []) {
        $product = Product::create(['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'LP-' . Str::random(8), 'weight' => 2, 'weight_unit' => 'kg', 'unit_cost' => 300]);
        Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_location_uuid' => ($this->bin)('P-' . Str::random(4))->uuid, 'quantity' => $units, 'reserved_quantity' => 0, 'available_quantity' => $units, 'status' => 'active', 'unit_cost' => 300, 'received_at' => now()]);
        $order = SalesOrder::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'customer_uuid' => (string) Str::uuid(), 'currency' => 'SGD', 'status' => 'confirmed', 'allow_partial' => true, 'order_number' => 'SO-' . Str::upper(Str::random(8))]);
        SalesOrderItem::create($line + ['company_uuid' => $this->company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'quantity_fulfilled' => 0, 'unit_price' => 1000, 'tax_rate' => 9, 'tax_name' => 'GST 9%', 'status' => 'pending']);
        $list = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
        Picking::start($list);
        foreach ($list->fresh()->items as $item) {
            $item->update(['located_at' => now(), 'scanned_at' => now()]);
            Picking::pick($list->fresh(), $item->uuid, (int) $item->quantity_requested);
        }
        Picking::complete($list->fresh());
        Packing::start($order);
        $show = Packing::show($order->fresh());
        foreach ($show['lines'] as $one) {
            Packing::set($order, $show['cartons'][0]['uuid'], $one['key'], $one['picked']);
        }
        $carton = Packing::show($order->fresh())['cartons'][0];
        Packing::edit($order, $carton['uuid'], ['weight' => $carton['expected'], 'status' => 'closed']);
        Packing::finish($order);

        return $order->fresh();
    };
    // some of what shipped comes back unopened and not needed, is restocked, and waits to be credited
    $this->returned = function (SalesOrder $order, int $units, float $fee = 10) {
        $bay = ($this->bin)('RET-' . Str::random(4));
        Warehouses::saveSettings($this->warehouse->fresh(), 'rules', ['defaults' => ['returns' => $bay->uuid]]);
        $line   = SalesReturns::form($order->fresh())['lines'][0];
        $return = SalesReturns::create($order->fresh(), ['fee_percent' => $fee, 'lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => $units, 'reason' => 'not_needed', 'condition' => 'unopened']]]);
        $mine   = $return->lines->first();
        $return = SalesReturns::receive($return, ['lines' => [$mine->uuid => $units]]);

        return SalesReturns::inspect($return->fresh(), ['lines' => [$mine->uuid => [['quantity' => $units, 'grade' => 'A', 'disposition' => 'restock', 'location_uuid' => ($this->bin)('A-' . Str::random(4))->uuid]]]], true);
    };
    $this->invoices = fn (SalesOrder $order) => Invoice::with('items')->where('subject_uuid', $order->uuid)->orderBy('id')->get();
});

afterEach(fn () => expect(array_map(fn ($e) => $e->getMessage(), $this->reported ?? []))->toBe([]));

test('ledger in pallet: an order that ships is invoiced once, with its lines, tax and total', function () {
    $order = ($this->packed)(6);
    $ship  = Shipping::ship($order, ['method' => 'pickup']);
    expect($ship->status)->toBe('shipped');

    $invoices = ($this->invoices)($order);
    expect($invoices)->toHaveCount(1);
    $invoice = $invoices[0];
    $line    = $order->items->first();
    expect($invoice->status)->toBe('sent')->and($invoice->currency)->toBe('SGD')->and($invoice->customer_uuid)->toBe($order->customer_uuid)
        ->and($invoice->subject_type)->toBe('pallet:sales-order')
        ->and([(int) $invoice->subtotal, (int) $invoice->tax, (int) $invoice->total_amount, (int) $invoice->balance])->toBe([6000, 540, 6540, 6540])
        ->and($invoice->total_amount)->toEqual(Selling::totalsOf($order->fresh())['total'])
        ->and($invoice->items)->toHaveCount(1)
        ->and([(int) $invoice->items[0]->quantity, (int) $invoice->items[0]->unit_price, (int) $invoice->items[0]->amount, (int) $invoice->items[0]->tax_amount])->toBe([6, 1000, 6000, 540])
        ->and(data_get($invoice->items[0]->meta, 'sales_order_item_uuid'))->toBe($line->uuid)
        ->and(data_get($invoice->meta, 'pallet.shipment_uuid'))->toBe($ship->uuid)
        ->and(ledgerJournals($this->company))->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 6540]]);

    // told again, and asked by hand: nothing more to bill
    OrderInvoices::shipment($ship->fresh(), 'shipped');
    Extensions::collect(Extensions::SHIPMENT_EVENTS, $ship->fresh(), 'delivered');
    expect(OrderInvoices::create($order->fresh()))->toBeNull()
        ->and(($this->invoices)($order))->toHaveCount(1)
        ->and(OrderInvoices::refusal($order->fresh()))->toContain('invoiced already')
        ->and(ledgerJournals($this->company))->toHaveCount(1);

    $view = OrderView::document($order->fresh());
    expect($view)->toMatchArray(['state' => 'open', 'total' => 6540, 'paid' => 0, 'balance' => 6540, 'can_create' => false, 'is_automatic' => true])
        ->and($view['invoices'][0])->toMatchArray(['number' => $invoice->number, 'status' => 'sent', 'total' => 6540, 'balance' => 6540, 'can_pay' => true, 'shipment' => $ship->number])
        ->and(OrderView::row($order->fresh()))->toMatchArray(['count' => 1, 'number' => $invoice->number, 'state' => 'open', 'balance' => 6540])
        ->and(collect(OrderView::timeline($order->fresh()))->pluck('action')->all())->toBe(["Invoice {$invoice->number} issued"]);
});

test('ledger in pallet: with invoicing on shipment switched off, nothing is made until somebody asks', function () {
    Setting::configureCompany('ledger.invoice-settings', ['pallet_auto_invoice' => false]);
    $order = ($this->packed)(4);
    expect(OrderView::document($order))->toMatchArray(['state' => 'none', 'can_create' => true, 'is_automatic' => false, 'uninvoiced' => ['units' => 4, 'total' => 4360]]);

    Shipping::ship($order, ['method' => 'pickup']);
    expect(($this->invoices)($order))->toHaveCount(0)->and(OrderView::row($order->fresh()))->toBeNull();

    $invoice = OrderInvoices::create($order->fresh());
    expect((int) $invoice->total_amount)->toBe(4360)->and(data_get($invoice->meta, 'pallet.shipment_uuid'))->toBeNull()
        ->and(OrderInvoices::create($order->fresh()))->toBeNull()
        ->and(($this->invoices)($order))->toHaveCount(1);
});

test('ledger in pallet: invoiced before it ships, shipping adds nothing; parts add up to the order with discount and shipping', function () {
    $order = ($this->packed)(7, ['shipping' => 1250], ['unit_price' => 333, 'discount' => 12.5]);
    $line  = $order->items->first();
    $whole = Selling::totalsOf($order->fresh());

    $first  = OrderInvoices::create($order->fresh(), null, [$line->uuid => 3]);
    $second = OrderInvoices::create($order->fresh(), null, [$line->uuid => 2]);
    expect($first->items)->toHaveCount(2)->and(data_get($first->items[1]->meta, 'kind'))->toBe('shipping')
        ->and($second->items)->toHaveCount(1)
        ->and(OrderView::document($order->fresh())['uninvoiced']['units'])->toBe(2);

    // the rest goes on the invoice the shipment makes, and no unit is billed twice
    Shipping::ship($order->fresh(), ['method' => 'pickup']);
    $all = ($this->invoices)($order);
    expect($all)->toHaveCount(3)
        ->and((int) $all->flatMap->items->filter(fn ($item) => data_get($item->meta, 'sales_order_item_uuid'))->sum('quantity'))->toBe(7)
        ->and((int) $all->sum('subtotal'))->toBe((int) $whole['net'] + 1250)
        ->and((int) $all->sum('tax'))->toBe((int) $whole['tax'])
        ->and((int) $all->sum('total_amount'))->toBe((int) $whole['total'])
        ->and(OrderInvoices::draft($order->fresh())['total'])->toBe(0);
});

test('ledger in pallet: a shipment undone voids its invoice while nobody paid, and shipping again bills again', function () {
    $order = ($this->packed)(2);
    $ship  = Shipping::ship($order, ['method' => 'pickup']);
    $first = ($this->invoices)($order)[0];

    Shipping::undo($ship);
    expect($first->fresh()->status)->toBe('void')->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(0)->and(OrderView::document($order->fresh()))->toMatchArray(['state' => 'none', 'balance' => 0]);

    Shipping::ship($order->fresh(), ['method' => 'pickup']);
    $all = ($this->invoices)($order);
    expect($all)->toHaveCount(2)->and($all[1]->status)->toBe('sent')->and((int) $all[1]->total_amount)->toBe(2180)->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(2180);
});

test('ledger in pallet: a shipment undone after its invoice was paid keeps the invoice and marks it', function () {
    $order = ($this->packed)(2);
    $ship  = Shipping::ship($order, ['method' => 'pickup']);
    $first = ($this->invoices)($order)[0];
    app(InvoiceService::class)->recordPayment($first, 500);

    Shipping::undo($ship);
    expect($first->fresh()->status)->toBe('partial')->and(OrderView::document($order->fresh())['invoices'][0])->toMatchArray(['is_orphaned' => true, 'is_void' => false, 'paid' => 500]);

    // shipped again, the units are still on that invoice: nothing is billed twice
    Shipping::ship($order->fresh(), ['method' => 'pickup']);
    expect(($this->invoices)($order))->toHaveCount(1);
});

test('ledger in pallet: a return Pallet credits gets one credit note against the invoice, to Pallet’s own total', function () {
    $order = ($this->packed)(6);
    Shipping::ship($order, ['method' => 'pickup']);
    $invoice = ($this->invoices)($order)[0];
    $return  = ($this->returned)($order, 3);

    $sum = SalesReturns::figures($return->fresh());
    expect($sum)->toMatchArray(['value' => 3000, 'fee' => 300, 'net' => 2700, 'tax' => 243, 'total' => 2943])
        // before anybody credits it, Pallet shows what Ledger will write
        ->and(Extensions::collect(Extensions::RETURN_CREDITS, $return->fresh(), true)->pluck('text')->all())->toBe(["Credit note for S\$29.43 against invoice {$invoice->number}"])
        ->and(CreditNote::count())->toBe(CreditNote::where('company_uuid', '!=', $this->company)->count());

    $return = SalesReturns::credit($return->fresh(), ['settle_as' => 'credit_note']);
    $notes  = CreditNote::with('items')->where('invoice_uuid', $invoice->uuid)->get();
    expect($notes)->toHaveCount(1);
    $note = $notes[0];
    expect([(int) $note->subtotal, (int) $note->tax, (int) $note->total_amount, (int) $note->applied_amount, (int) $note->refund_amount])->toBe([2700, 243, 2943, 2943, 0])
        ->and($note->number)->toBe($return->credit_number)
        ->and($note->items->pluck('description')->all())->toBe([$invoice->items[0]->description, 'Restocking fee'])
        ->and([(int) $note->items[0]->quantity, (int) $note->items[0]->amount, (int) $note->items[1]->amount])->toBe([3, 3000, -300])
        ->and(data_get($note->meta, 'source.number'))->toBe($return->number)
        ->and((int) $invoice->fresh()->balance)->toBe(6540 - 2943)
        ->and(ledgerJournals($this->company))->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 6540], ['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 2943]])
        ->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(6540 - 2943)
        ->and(data_get($return->fresh()->meta, 'wrote.0.name'))->toBe("Credit note {$note->number}")
        ->and(data_get($return->fresh()->meta, 'wrote.0.text'))->toContain("off invoice {$invoice->number}");

    // Pallet asked twice (a retry, a second listener): still one
    Extensions::collect(Extensions::RETURN_CREDITS, $return->fresh(), false);
    expect(CreditNote::where('invoice_uuid', $invoice->uuid)->count())->toBe(1);

    // a second return of the same order gets its own credit note, for what is left of the line
    $second = ($this->returned)($order, 2, 0);
    SalesReturns::credit($second->fresh(), ['settle_as' => 'credit_note']);
    $notes = CreditNote::where('invoice_uuid', $invoice->uuid)->orderBy('id')->get();
    expect($notes)->toHaveCount(2)->and((int) $notes[1]->total_amount)->toBe(2180)->and((int) $invoice->fresh()->balance)->toBe(6540 - 2943 - 2180);

    $view = OrderView::document($order->fresh());
    expect($view['credited'])->toBe(2943 + 2180)->and($view['credit_notes'][0])->toMatchArray(['number' => $note->number, 'total' => 2943, 'applied' => 2943, 'invoice' => $invoice->number, 'return' => $return->number]);
});

test('ledger in pallet: a return settled as a refund pays back through the gateway that took the payment', function () {
    $order = ($this->packed)(6);
    Shipping::ship($order, ['method' => 'pickup']);
    $invoice = ($this->invoices)($order)[0];
    $paid    = 'pay_' . Str::random(8);
    ledgerGatewayPayment($invoice, 6540, $paid);
    expect($invoice->fresh()->status)->toBe('paid')->and(OrderView::document($order->fresh())['state'])->toBe('paid');

    $return = SalesReturns::credit(($this->returned)($order, 3)->fresh(), ['settle_as' => 'refund']);
    $note   = CreditNote::where('invoice_uuid', $invoice->uuid)->first();
    expect([(int) $note->total_amount, (int) $note->applied_amount, (int) $note->refund_amount, (int) $note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([2943, 0, 2943, 2943, 'refunded', 'gateway'])
        ->and(LedgerPalletFakeDriver::$refunds)->toBe([['payment' => $paid, 'amount' => 2943, 'credit_note' => $note->uuid]])
        ->and(ledgerJournals($this->company, 'credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 2943]])
        ->and(ledgerBalance($this->company, 'AR-DEFAULT'))->toBe(0)
        ->and(ledgerBalance($this->company, 'CASH-DEFAULT'))->toBe(6540 - 2943)
        ->and((int) data_get($invoice->fresh()->meta, 'refunded_amount'))->toBe(2943)
        ->and(data_get($return->fresh()->meta, 'wrote.0.text'))->toContain('S$29.43 refunded');
});

test('ledger in pallet: settled as a credit note on a paid invoice, the money stays as the customer’s credit', function () {
    $order = ($this->packed)(4);
    Shipping::ship($order, ['method' => 'pickup']);
    $invoice = ($this->invoices)($order)[0];
    app(InvoiceService::class)->recordPayment($invoice, 4360, ['payment_method' => 'bank_transfer']);

    $return = SalesReturns::credit(($this->returned)($order, 1, 0)->fresh(), ['settle_as' => 'credit_note']);
    $note   = CreditNote::where('invoice_uuid', $invoice->uuid)->first();
    expect([(int) $note->total_amount, (int) $note->refund_amount, $note->unapplied()])->toBe([1090, 0, 1090])
        ->and(LedgerPalletFakeDriver::$refunds)->toBe([])
        ->and(data_get($return->fresh()->meta, 'wrote.0.text'))->toContain('kept as credit');
});

test('ledger in pallet: an order with no invoice says so on the return, and Pallet credits it all the same', function () {
    Setting::configureCompany('ledger.invoice-settings', ['pallet_auto_invoice' => false]);
    $order = ($this->packed)(3);
    Shipping::ship($order, ['method' => 'pickup']);

    $return = SalesReturns::credit(($this->returned)($order, 1)->fresh(), ['settle_as' => 'credit_note']);
    expect($return->credit_number)->not->toBeNull()->and((float) $return->credit_total)->toBe(981.0)
        ->and(data_get($return->fresh()->meta, 'wrote.0.text'))->toContain('no invoice in Ledger')
        ->and(CreditNote::where('company_uuid', $this->company)->count())->toBe(0);
});

test('ledger in pallet: without Ledger, Pallet ships and credits as it always did', function () {
    Extensions::forget();
    $order = ($this->packed)(3);
    $ship  = Shipping::ship($order, ['method' => 'pickup']);
    expect($ship->status)->toBe('shipped')->and($order->fresh()->status)->toBe('fulfilled')->and(($this->invoices)($order))->toHaveCount(0);

    $return = SalesReturns::credit(($this->returned)($order, 2)->fresh(), ['settle_as' => 'credit_note']);
    expect($return->credit_number)->not->toBeNull()->and(data_get($return->fresh()->meta, 'wrote'))->toBeNull()
        ->and(CreditNote::where('company_uuid', $this->company)->count())->toBe(0)
        ->and(Extensions::keyed(Extensions::SALES_DOCUMENT, $order->fresh()))->toBe([]);
});

test('ledger in pallet: before Ledger’s migration has run it adds and writes nothing', function () {
    $order = ($this->packed)(2);
    // as on a server where the credit note tables are not there yet
    (new ReflectionProperty(Extension::class, 'ready'))->setValue(null, false);

    Shipping::ship($order, ['method' => 'pickup']);
    expect(($this->invoices)($order))->toHaveCount(0)->and(Extensions::keyed(Extensions::SALES_DOCUMENT, $order->fresh()))->toBe(['ledger' => null])
        ->and(Extensions::collect(Extensions::RETURN_CREDITS, new SalesReturn(['sales_order_uuid' => $order->uuid]), true)->all())->toBe([]);
    Extension::flush();
});

test('ledger in pallet: an order another channel sold is not invoiced when it ships', function () {
    $order = ($this->packed)(2, ['channel' => 'storefront']);
    Shipping::ship($order, ['method' => 'pickup']);

    expect(($this->invoices)($order))->toHaveCount(0)->and(OrderView::document($order->fresh()))->toBeNull();
});
