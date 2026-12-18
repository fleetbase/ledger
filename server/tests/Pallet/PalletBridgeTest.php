<?php

use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\PalletController;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\SettingController;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Services\CreditNoteService;
use Fleetbase\Ledger\Support\Pallet\Extension;
use Fleetbase\Ledger\Support\Pallet\OrderInvoices;
use Fleetbase\Ledger\Support\Pallet\OrderView;
use Fleetbase\Ledger\Support\Pallet\ReturnCredits;
use Fleetbase\Ledger\Tests\CreditNotes\FakeGatewayDriver;
use Fleetbase\Ledger\Tests\Pallet\PalletWorld as World;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\SalesReturns;
use Fleetbase\Pallet\Support\Selling;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Ledger in Pallet: a sales order is invoiced when it ships, a return Pallet credits gets a credit
 * note, and the order's document carries what Ledger knows of it. Runs in Ledger's own suite on
 * stand-ins for the Pallet classes the bridge touches (PalletDoubles, PalletWorld); the same bridge
 * runs against the real Pallet in LedgerPalletBridgeTest, where both are installed.
 */
beforeEach(function () {
    // Beside Pallet itself (its suite has `peopleTables`), LedgerPalletBridgeTest runs the bridge against the real thing.
    if (function_exists('peopleTables')) {
        $this->markTestSkipped('Runs in Ledger’s own suite, on stand-ins for Pallet.');
    }
    World::boot();
});
afterEach(fn () => function_exists('peopleTables') || World::tearDown());

/** A credit note service that fails when asked to issue, to see what a return is told. */
class PalletBridgeFailingNotes extends CreditNoteService
{
    public static ?Throwable $fails = null;

    public function issue(Invoice $invoice, array $data): CreditNote
    {
        throw static::$fails;
    }
}

test('an order that ships is invoiced once, with its lines, tax and total', function () {
    $order = World::order([['Part', 6, 1000, 9, 0, 'GST 9%']], ['customer_reference_code' => 'PO-77']);
    $ship  = World::ship($order);

    $invoices = World::invoicesOf($order);
    expect($invoices)->toHaveCount(1);
    $invoice = $invoices[0];
    $line    = $order->items->first();
    expect($invoice->status)->toBe('sent')->and($invoice->currency)->toBe('SGD')->and($invoice->customer_uuid)->toBe($order->customer_uuid)
        ->and($invoice->getRawOriginal('customer_type'))->toContain('Contact')
        ->and($invoice->company_uuid)->toBe(World::COMPANY)
        ->and([$invoice->subject_type, $invoice->subject_uuid])->toBe(['pallet:sales-order', $order->uuid])
        ->and([(int) $invoice->subtotal, (int) $invoice->tax, (int) $invoice->total_amount, (int) $invoice->balance])->toBe([6000, 540, 6540, 6540])
        ->and((int) $invoice->total_amount)->toBe(Selling::totals($order->items->map(fn ($item) => Selling::line($item)))['total'])
        ->and($invoice->items)->toHaveCount(1)
        ->and([$invoice->items[0]->description, (int) $invoice->items[0]->quantity, (int) $invoice->items[0]->unit_price, (int) $invoice->items[0]->amount, (int) $invoice->items[0]->tax_amount])->toBe(['Part', 6, 1000, 6000, 540])
        ->and($invoice->items[0]->meta)->toMatchArray(['sales_order_item_uuid' => $line->uuid, 'sku' => 'SKU-1-0', 'list_price' => 1000.0, 'discount' => 0.0, 'tax_name' => 'GST 9%'])
        ->and($invoice->meta['source'])->toBe(['type' => 'pallet:sales-order', 'uuid' => $order->uuid, 'id' => $order->public_id, 'number' => 'SO-0001'])
        ->and($invoice->meta['pallet'])->toBe(['sales_order_uuid' => $order->uuid, 'order_number' => 'SO-0001', 'customer_po' => 'PO-77', 'shipment_uuid' => $ship->uuid, 'shipment_number' => $ship->number])
        // the sale is revenue from the moment it is invoiced, and other extensions hear of the invoice
        ->and(World::journals())->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 6540]])
        ->and(World::events(InvoiceSaved::class))->toHaveCount(1);

    // told again, told it was delivered, and asked by hand: nothing more to bill
    World::tell($ship->fresh(), 'shipped');
    World::tell($ship->fresh(), 'delivered');
    expect(OrderInvoices::create($order->fresh(), $ship)->is($invoice))->toBeTrue()
        ->and(OrderInvoices::create($order->fresh()))->toBeNull()
        ->and(World::invoicesOf($order))->toHaveCount(1)
        ->and(OrderInvoices::refusal($order->fresh()))->toBe('Everything on SO-0001 is invoiced already.')
        ->and(World::journals())->toHaveCount(1);

    $view = OrderView::document($order->fresh());
    expect($view)->toMatchArray(['currency' => 'SGD', 'state' => 'open', 'total' => 6540, 'paid' => 0, 'balance' => 6540, 'credited' => 0, 'can_create' => false, 'refusal' => 'Everything on SO-0001 is invoiced already.', 'can_view' => true, 'is_automatic' => true, 'uninvoiced' => ['units' => 0, 'total' => 0], 'credit_notes' => []])
        ->and($view['has_shipped'])->toBeTrue()
        ->and($view['invoices'])->toBe([[
            'id'    => $invoice->public_id, 'uuid' => $invoice->uuid, 'number' => $invoice->number, 'status' => 'sent', 'date' => now()->toDateString(), 'due_date' => $invoice->due_date?->toDateString(), 'currency' => 'SGD',
            'total' => 6540, 'paid' => 0, 'balance' => 6540, 'credited' => 0, 'shipment' => $ship->number, 'is_void' => false, 'can_pay' => true, 'is_orphaned' => false,
        ]])
        ->and(OrderView::row($order->fresh()))->toBe(['count' => 1, 'number' => $invoice->number, 'state' => 'open', 'balance' => 6540, 'total' => 6540])
        ->and(OrderView::timeline($order->fresh()))->toBe([['kind' => 'ledger', 'label' => 'Ledger', 'action' => "Invoice {$invoice->number} issued", 'id' => "ledger-invoice-{$invoice->uuid}", 'at' => $invoice->created_at->toIso8601String(), 'by' => null, 'why' => $ship->number, 'meta' => ['invoice' => $invoice->number, 'amount' => 6540]]]);
});

test('what Pallet asks at its extension points is answered by Ledger, under its own key', function () {
    $order   = World::order([['Part', 2, 1000, 0]]);
    $ship    = World::ship($order);
    $invoice = World::invoicesOf($order)[0];

    expect(Extension::installed())->toBeTrue()->and(Extension::ready())->toBeTrue()
        ->and(array_keys(Extensions::all(Extensions::SHIPMENT_EVENTS)))->toBe(['ledger'])
        ->and(Extensions::keyed(Extensions::SALES_ROWS, $order))->toBe(['ledger' => OrderView::row($order)])
        ->and(Extensions::keyed(Extensions::SALES_DOCUMENT, $order)['ledger']['invoices'][0]['number'])->toBe($invoice->number)
        ->and(Extensions::collect(Extensions::SALES_TIMELINE, $order)->pluck('action')->all())->toBe(["Invoice {$invoice->number} issued"])
        ->and(Extensions::get(Extensions::SALES_EXPORT, 'ledger_invoices')['label'])->toBe('Invoices')
        ->and(Extensions::get(Extensions::SALES_EXPORT, 'ledger_invoices')['value']($order))->toBe($invoice->number);

    // a second invoice of the order is listed beside the first in the export
    World::tell($ship, 'undone');
    World::ship($order->fresh());
    expect(Extensions::get(Extensions::SALES_EXPORT, 'ledger_invoices')['value']($order))->toBe(World::invoicesOf($order)->pluck('number')->implode(', '))
        ->and(World::invoicesOf($order))->toHaveCount(2);

    // a provider that boots twice registers once
    Extension::register();
    expect(Extensions::all(Extensions::SHIPMENT_EVENTS))->toHaveCount(1)->and(Extensions::all(Extensions::SALES_EXPORT))->toHaveCount(1);
});

test('before Ledger’s migration has run it adds and writes nothing', function () {
    $order = World::order([['Part', 2, 1000, 0]]);
    World::$capsule->getConnection('testing')->getSchemaBuilder()->drop('ledger_credit_notes');
    Extension::flush();

    expect(Extension::ready())->toBeFalse();
    $ship = World::ship($order);
    expect(World::invoicesOf($order))->toHaveCount(0)
        ->and(Extensions::keyed(Extensions::SALES_ROWS, $order))->toBe(['ledger' => null])
        ->and(Extensions::keyed(Extensions::SALES_DOCUMENT, $order))->toBe(['ledger' => null])
        ->and(Extensions::collect(Extensions::SALES_TIMELINE, $order)->all())->toBe([])
        ->and(Extensions::collect(Extensions::RETURN_CREDITS, new SalesReturn(['sales_order_uuid' => $order->uuid]), true)->all())->toBe([])
        ->and(Extensions::get(Extensions::SALES_EXPORT, 'ledger_invoices')['value']($order))->toBeNull();

    // the order's page asks Ledger and is told there is nothing here
    expect(fn () => (new PalletController())->salesOrder($order->uuid))->toThrow(HttpException::class)
        ->and(fn () => (new PalletController())->invoiceSalesOrder($order->uuid))->toThrow(HttpException::class);
    try {
        (new PalletController())->salesOrder($order->uuid);
    } catch (HttpException $notFound) {
        expect($notFound->getStatusCode())->toBe(404);
    }

    // the credit note tables are there but invoices have no subject yet: still not ready
    (require dirname(__DIR__, 2) . '/migrations/2026_12_18_000001_create_ledger_credit_notes_tables.php')->up();
    World::$capsule->getConnection('testing')->statement('drop index ledger_invoices_subject_index');
    World::$capsule->getConnection('testing')->getSchemaBuilder()->table('ledger_invoices', fn ($table) => $table->dropColumn(['subject_type', 'subject_uuid']));
    Extension::flush();
    expect(CreditNote::ready())->toBeTrue()->and(Extension::ready())->toBeFalse();
    World::tell($ship, 'shipped');
    expect(Invoice::query()->count())->toBe(0);
});

test('a database that cannot be asked is not ready, and is asked again the next time', function () {
    // the credit note tables were seen, and then the database went away before the invoices were looked at
    expect(CreditNote::ready())->toBeTrue();
    $connection = (new CreditNote())->getConnectionName();
    config()->set('fleetbase.connection.db', 'nowhere');
    expect(Extension::ready())->toBeFalse();

    config()->set('fleetbase.connection.db', $connection);
    expect(Extension::ready())->toBeTrue();
});

test('with invoicing on shipment switched off, nothing is made until somebody asks', function () {
    World::setting('ledger.invoice-settings', ['pallet_auto_invoice' => false]);
    $order = World::order([['Part', 4, 1000, 9]]);
    expect(Extension::isAutomatic())->toBeFalse()->and(Extension::isAutomatic('another-company'))->toBeTrue()
        ->and(OrderView::document($order))->toMatchArray(['state' => 'none', 'can_create' => true, 'refusal' => null, 'is_automatic' => false, 'has_shipped' => false, 'uninvoiced' => ['units' => 4, 'total' => 4360], 'invoices' => []]);

    World::ship($order);
    expect(World::invoicesOf($order))->toHaveCount(0)->and(OrderView::row($order->fresh()))->toBeNull()->and(OrderView::timeline($order))->toBe([]);

    // shipped with no invoice (as an order that shipped before Ledger was connected): the card is told, so it
    // does not promise an invoice "when it ships", and one can still be created
    World::setting('ledger.invoice-settings', ['pallet_auto_invoice' => true]);
    expect(OrderView::document($order->fresh()))->toMatchArray(['state' => 'none', 'is_automatic' => true, 'has_shipped' => true, 'can_create' => true, 'invoices' => []]);
    // a shipment that is only waiting for its driver has not shipped
    $waiting = World::order([['Part', 1, 1000, 0]]);
    World::shipment($waiting)->update(['status' => 'waiting']);
    expect(OrderView::document($waiting)['has_shipped'])->toBeFalse();
    World::setting('ledger.invoice-settings', ['pallet_auto_invoice' => false]);

    $invoice = OrderInvoices::create($order->fresh());
    expect((int) $invoice->total_amount)->toBe(4360)->and($invoice->status)->toBe('sent')
        ->and($invoice->meta['pallet'])->toBe(['sales_order_uuid' => $order->uuid, 'order_number' => 'SO-0001'])
        // a line with no tax name is grouped by its rate
        ->and(data_get($invoice->items[0]->meta, 'tax_name'))->toBeNull()
        ->and((int) $invoice->items[0]->tax_amount)->toBe(360)
        ->and(OrderInvoices::create($order->fresh()))->toBeNull()
        ->and(World::invoicesOf($order))->toHaveCount(1);
});

test('invoiced before it ships, shipping adds nothing; parts add up to the order with discount and shipping', function () {
    $order = World::order([['Part', 7, 333, 9, 12.5, 'GST 9%']], ['shipping' => 1250]);
    $line  = $order->items->first();
    $whole = Selling::totals([Selling::line($line)], 1250);
    expect($whole)->toMatchArray(['net' => 2040, 'shipping' => 1250, 'tax' => 296, 'total' => 3586]);

    $first  = OrderInvoices::create($order->fresh(), null, [$line->uuid => 3]);
    $second = OrderInvoices::create($order->fresh(), null, [$line->uuid => 2]);
    expect($first->items()->orderBy('id')->get()->map(fn ($item) => [$item->description, (int) $item->quantity, (int) $item->unit_price, (int) $item->amount, (float) $item->tax_rate, (int) $item->tax_amount])->all())->toBe([
        ['Part (less 12.5%)', 3, 291, 874, 9.0, 78],
        // the shipping charge goes on the first invoice, taxed with the largest tax; the cent rounding left over goes on the largest line
        ['Shipping', 1, 1250, 1250, 9.0, 113],
    ])
        ->and(data_get($first->items()->orderBy('id')->get()[1]->meta, 'kind'))->toBe('shipping')
        ->and([(int) $first->subtotal, (int) $first->tax, (int) $first->total_amount])->toBe([2124, 191, 2315])
        ->and($second->items)->toHaveCount(1)
        ->and([(int) $second->subtotal, (int) $second->tax])->toBe([583, 53])
        ->and(OrderInvoices::billed($order))->toBe(['units' => [$line->uuid => 5], 'has_shipping' => true])
        ->and(OrderInvoices::draft($order->fresh()))->toMatchArray(['units' => 2, 'subtotal' => 583, 'tax' => 52, 'total' => 635, 'has_shipping' => false])
        ->and(OrderView::document($order->fresh())['uninvoiced'])->toBe(['units' => 2, 'total' => 635]);

    // the rest goes on the invoice the shipment makes, and no unit is billed twice
    World::ship($order->fresh());
    $all = World::invoicesOf($order);
    expect($all)->toHaveCount(3)
        ->and((int) $all->flatMap->items->filter(fn ($item) => data_get($item->meta, 'sales_order_item_uuid'))->sum('quantity'))->toBe(7)
        ->and((int) $all->sum('subtotal'))->toBe($whole['net'] + 1250)
        ->and((int) $all->sum('tax'))->toBe($whole['tax'])
        ->and((int) $all->sum('total_amount'))->toBe($whole['total'])
        ->and(OrderInvoices::draft($order->fresh()))->toBe(['lines' => [], 'units' => 0, 'subtotal' => 0, 'tax' => 0, 'total' => 0, 'has_shipping' => false]);

    // asked for more units than a line has left, or for none: only what is left, or nothing
    $other = World::order([['Bolt', 2, 100, 0]]);
    $bolt  = $other->items->first()->uuid;
    expect(OrderInvoices::draft($other, [$bolt => 5])['units'])->toBe(2)
        ->and(OrderInvoices::draft($other, [$bolt => -1])['lines'])->toBe([])
        ->and(OrderInvoices::draft($other, [])['lines'])->toBe([])
        ->and(OrderInvoices::create($other, null, [$bolt => 0]))->toBeNull();
});

test('each tax is worked out on its own, a product’s variant names its line, and shipping without tax is not taxed', function () {
    $order = World::order([['Shirt', 3, 1999, 9, 0, 'GST 9%'], ['Book', 2, 1505, 5], ['Voucher', 1, 500, 0]], ['shipping' => 300]);
    World::variant($order->items[0], 'Large', 'SHIRT-L');
    $lines = $order->fresh('items')->items->map(fn ($item) => Selling::line($item));
    $whole = Selling::totals($lines, 300);

    // in two parts: one shirt and the books first, the rest after
    World::ship($order->fresh(), [1, 2, 0]);
    World::ship($order->fresh(), [2, 0, 1]);
    $all = World::invoicesOf($order);
    expect($all)->toHaveCount(2)
        ->and($all[0]->items->map(fn ($item) => [$item->description, (int) $item->quantity, (int) $item->amount, (int) $item->tax_amount])->all())->toBe([
            ['Shirt · Large', 1, 1999, 180],
            ['Book', 2, 3010, 151],
            // shipping joins the largest tax of the whole order: the shirts'
            ['Shipping', 1, 300, 27],
        ])
        ->and(data_get($all[0]->items[0]->meta, 'sku'))->toBe('SHIRT-L')
        ->and(data_get($all[0]->items[1]->meta, 'tax_name'))->toBeNull()
        ->and((int) $all->sum('tax'))->toBe($whole['tax'])
        ->and((int) $all->sum('total_amount'))->toBe($whole['total'])
        ->and($all[1]->items->pluck('description')->all())->toBe(['Shirt · Large', 'Voucher']);

    // nothing on the order is taxed: the shipping line carries no tax either
    $plain                    = World::order([['Crate', 1, 1000, 0]], ['shipping' => 250, 'currency' => null, 'customer_uuid' => null]);
    PalletSettings::$currency = 'EUR';
    $invoice                  = OrderInvoices::create($plain);
    expect($invoice->items()->orderBy('id')->get()->map(fn ($item) => [$item->description, (int) $item->amount, (float) $item->tax_rate, (int) $item->tax_amount])->all())->toBe([['Crate', 1000, 0.0, 0], ['Shipping', 250, 0.0, 0]])
        // an order without a currency of its own is billed in Pallet's, and one without a customer has none
        ->and($invoice->currency)->toBe('EUR')
        ->and($invoice->customer_uuid)->toBeNull()->and($invoice->getRawOriginal('customer_type'))->toBeNull();
});

test('cartons packed by product, the older way, are billed on the order line of that product', function () {
    $order = World::order([['Part', 3, 1000, 0], ['Other', 2, 500, 0]]);
    $ship  = World::shipment($order, [2, 1], false);
    // a carton line of something that is not on the order bills nothing
    Fleetbase\Pallet\Models\PackageItem::create(['package_uuid' => Fleetbase\Pallet\Models\Package::where('shipment_uuid', $ship->uuid)->value('uuid'), 'product_uuid' => 'not-on-the-order', 'quantity' => 9]);
    World::tell($ship, 'shipped');

    expect(World::invoicesOf($order)[0]->items->map(fn ($item) => [$item->description, (int) $item->quantity])->all())->toBe([['Part', 2], ['Other', 1]]);
});

test('a shipment of an order that is gone, or of nothing at all, bills nothing', function () {
    $ship = Shipment::create(['company_uuid' => World::COMPANY, 'sales_order_uuid' => 'gone', 'number' => 'SHP-X']);
    World::tell($ship, 'shipped');
    World::tell($ship, 'undone');
    expect(Invoice::query()->count())->toBe(0);

    // an empty shipment of a real order
    $order = World::order([['Part', 1, 1000, 0]]);
    World::ship($order, [0]);
    expect(Invoice::query()->count())->toBe(0);
});

test('a shipment undone voids its invoice while nobody paid, and shipping again bills again', function () {
    $order = World::order([['Part', 2, 1000, 9]]);
    $ship  = World::ship($order);
    $first = World::invoicesOf($order)[0];

    World::tell($ship, 'undone');
    expect($first->fresh()->status)->toBe('void')
        ->and(data_get($first->fresh()->meta, 'void_reason'))->toBe("Shipment {$ship->number} was undone")
        ->and(World::balance('AR-DEFAULT'))->toBe(0)
        ->and(OrderView::document($order->fresh()))->toMatchArray(['state' => 'none', 'total' => 0, 'balance' => 0, 'can_create' => true, 'uninvoiced' => ['units' => 2, 'total' => 2180]])
        ->and(OrderView::document($order->fresh())['invoices'][0])->toMatchArray(['is_void' => true, 'can_pay' => false, 'status' => 'void'])
        ->and(OrderView::row($order))->toBeNull();

    // told again that it was undone: it is void already
    World::tell($ship, 'undone');
    expect(World::logged('warning'))->toBe([]);

    World::ship($order->fresh());
    $all = World::invoicesOf($order);
    expect($all)->toHaveCount(2)->and($all[1]->status)->toBe('sent')->and((int) $all[1]->total_amount)->toBe(2180)->and(World::balance('AR-DEFAULT'))->toBe(2180)
        ->and(OrderInvoices::of($order)->pluck('status')->all())->toBe(['void', 'sent'])
        ->and(OrderInvoices::of($order, false)->pluck('status')->all())->toBe(['sent'])
        ->and(OrderView::row($order))->toMatchArray(['count' => 1, 'number' => $all[1]->number]);
});

test('a shipment undone after its invoice was paid keeps the invoice and marks it', function () {
    $order = World::order([['Part', 2, 1000, 9]]);
    $ship  = World::ship($order);
    $first = World::invoicesOf($order)[0];
    World::invoices()->recordPayment($first, 500);

    World::tell($ship, 'undone');
    $first = $first->fresh();
    expect($first->status)->toBe('partial')
        ->and(data_get($first->meta, 'pallet.kept_because'))->toBe('An invoice with payments cannot be voided. Refund it instead.')
        ->and(data_get($first->meta, 'pallet.shipment_undone_at'))->not->toBeNull()
        ->and(data_get($first->meta, 'pallet.shipment_uuid'))->toBe($ship->uuid)
        ->and(World::logged('warning'))->toBe(['[Ledger] A Pallet shipment was undone but its invoice has money or credit against it.'])
        ->and(OrderView::document($order->fresh()))->toMatchArray(['state' => 'part', 'paid' => 500, 'balance' => 1680])
        ->and(OrderView::document($order->fresh())['invoices'][0])->toMatchArray(['is_orphaned' => true, 'is_void' => false, 'paid' => 500, 'can_pay' => true])
        ->and(OrderView::row($order))->toMatchArray(['state' => 'part', 'balance' => 1680, 'total' => 2180]);

    // shipped again, the units are still on that invoice: nothing is billed twice
    World::ship($order->fresh());
    expect(World::invoicesOf($order))->toHaveCount(1);
});

test('an order another channel sold is not invoiced: not when it ships, and not by hand', function () {
    foreach (['storefront', 'shopify'] as $channel) {
        $order = World::order([['Part', 2, 1000, 0]], ['channel' => $channel]);
        expect(OrderInvoices::isOwnChannel($order))->toBeFalse();

        World::ship($order);
        expect(World::invoicesOf($order))->toHaveCount(0)
            // nothing of Ledger shows on it, and a return of it is none of Ledger's
            ->and(OrderView::document($order->fresh()))->toBeNull()
            ->and(OrderView::row($order))->toBeNull()
            ->and(World::preview(World::returned($order, [[0, 1]])))->toBe([])
            ->and(OrderInvoices::refusal($order))->toBe("{$order->order_number} was sold through {$channel}, which billed it. Ledger does not invoice it.");

        $response = (new PalletController())->invoiceSalesOrder($order->uuid);
        expect($response->getStatusCode())->toBe(422)
            ->and(World::json($response))->toBe(['errors' => ["{$order->order_number} was sold through {$channel}, which billed it. Ledger does not invoice it."]])
            ->and(World::json((new PalletController())->salesOrder($order->uuid)))->toBe(['ledger' => null]);
    }
    expect(Invoice::query()->count())->toBe(0);

    // Pallet's own channels are: an order somebody keyed in, one from its API, and one from before channels
    foreach (['manual', 'api', null, ''] as $channel) {
        expect(OrderInvoices::isOwnChannel(new SalesOrder(['channel' => $channel])))->toBeTrue();
    }
    expect(Extension::OWN_CHANNELS)->toBe(['manual', 'api']);
});

test('the order’s Create invoice bills what is not billed yet, for who may create invoices', function () {
    World::setting('ledger.invoice-settings', ['pallet_auto_invoice' => false]);
    $order = World::order([['Part', 3, 1000, 0]]);
    $ask   = fn (string $id) => (new PalletController())->invoiceSalesOrder($id);

    // somebody who may not create invoices
    World::actAs('user', ['ledger view invoice'], ['ledger create invoice']);
    $response = $ask($order->uuid);
    expect($response->getStatusCode())->toBe(403)
        ->and(World::json($response))->toBe(['errors' => ['You do not have permission to create invoices in Ledger. An administrator can give it to you in IAM.']])
        ->and(Invoice::query()->count())->toBe(0)
        // and the card says why there is no button
        ->and(World::json((new PalletController())->salesOrder($order->public_id))['ledger'])->toMatchArray(['can_create' => false, 'can_view' => true, 'refusal' => 'You do not have permission to create invoices in Ledger. An administrator can give it to you in IAM.']);

    // somebody who may, but not look at invoices
    World::actAs('user', ['ledger create invoice'], ['ledger view invoice']);
    $made = World::json($ask($order->public_id));
    expect($made['invoice'])->toBe(['id' => World::invoicesOf($order)[0]->public_id, 'number' => World::invoicesOf($order)[0]->number])
        ->and($made['ledger'])->toMatchArray(['state' => 'open', 'total' => 3000, 'can_create' => false, 'can_view' => false, 'refusal' => 'Everything on SO-0001 is invoiced already.']);

    // asked again there is nothing left
    $response = $ask($order->uuid);
    expect($response->getStatusCode())->toBe(422)->and(World::json($response))->toBe(['errors' => ['Everything on SO-0001 is invoiced already.']])
        ->and(Invoice::query()->count())->toBe(1);

    // a draft, a cancelled order and one with nothing to charge are refused with the reason
    $draft     = World::order([['Part', 1, 1000, 0]], ['status' => 'draft']);
    $cancelled = World::order([['Part', 1, 1000, 0]], ['status' => 'cancelled', 'order_number' => null]);
    $free      = World::order([['Sample', 1, 0, 0]]);
    expect(World::json($ask($draft->uuid)))->toBe(['errors' => ['SO-0002 is a draft. Place it first.']])
        ->and(World::json($ask($cancelled->uuid)))->toBe(['errors' => ["{$cancelled->public_id} is cancelled."]])
        ->and(World::json($ask($free->uuid)))->toBe(['errors' => ['SO-0004 has nothing to charge.']])
        ->and(OrderInvoices::refusal(World::order()))->toBeNull();

    // another company's order is not there
    session(['company' => 'another-company']);
    expect(fn () => $ask($order->uuid))->toThrow(ModelNotFoundException::class)
        ->and(fn () => (new PalletController())->salesOrder($order->uuid))->toThrow(ModelNotFoundException::class);
});

test('an invoice made for an order is emailed only when Ledger’s own auto-send is on, and a failure there keeps the invoice', function () {
    World::setting('ledger.invoice-settings', ['auto_send_on_creation' => true]);
    $order = World::order([['Part', 1, 1000, 0]]);
    World::ship($order);

    // the customer has no email to send it to: the invoice stands, issued, and the failure is logged
    $invoice = World::invoicesOf($order)[0];
    expect($invoice->status)->toBe('sent')
        ->and(World::logged('warning'))->toBe(['[Ledger] Invoice auto-send on creation failed.']);
});

test('a return Pallet credits gets one credit note against the invoice, to Pallet’s own total', function () {
    $order = World::order([['Part', 6, 1000, 9, 0, 'GST 9%']]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    $return  = World::returned($order, [[0, 3]]);

    expect(SalesReturns::figures($return))->toMatchArray(['value' => 3000, 'fee' => 300, 'net' => 2700, 'tax' => 243, 'total' => 2943])
        // before anybody credits it, Pallet shows what Ledger will write
        ->and(World::preview($return))->toBe([['name' => 'Ledger', 'text' => "Credit note for S\$29.43 against invoice {$invoice->number}", 'url' => null]])
        ->and(CreditNote::count())->toBe(0);

    $return = World::credit($return);
    $notes  = CreditNote::with('items')->where('invoice_uuid', $invoice->uuid)->get();
    expect($notes)->toHaveCount(1);
    $note = $notes[0];
    expect([$note->subtotal, $note->tax, $note->total_amount, $note->applied_amount, $note->refund_amount])->toBe([2700, 243, 2943, 2943, 0])
        // Pallet's own number for the credit, while nobody has it
        ->and($note->number)->toBe($return->credit_number)->and($note->number)->toBe('CN-' . now()->format('Y') . '-0001')
        ->and($note->reason)->toBe("Return {$return->number}")
        ->and($note->source_key)->toBe("pallet:sales-return:{$return->uuid}:0:{$invoice->uuid}")
        ->and($note->items->map(fn ($item) => [$item->description, $item->quantity, $item->unit_price, $item->amount, $item->tax_amount])->all())->toBe([['Part', 3, 1000, 3000, 270], ['Restocking fee', 1, -300, -300, -27]])
        ->and($note->items[0]->meta)->toBe(['sales_return_line_uuid' => $return->lines[0]->uuid])
        ->and($note->items[1]->meta)->toBe(['kind' => 'restocking-fee'])
        ->and($note->meta['source'])->toBe(['type' => 'pallet:sales-return', 'uuid' => $return->uuid, 'number' => $return->number, 'sales_order_uuid' => $order->uuid, 'order_number' => 'SO-0001', 'settled_as' => 'credit_note'])
        ->and((int) $invoice->fresh()->balance)->toBe(6540 - 2943)
        ->and(World::journals())->toBe([['revenue_recognition', 'AR-DEFAULT', 'REV-DEFAULT', 6540], ['credit_note', 'REV-DEFAULT', 'AR-DEFAULT', 2943]])
        ->and(World::balance('AR-DEFAULT'))->toBe(6540 - 2943)
        ->and(data_get($return->meta, 'wrote'))->toBe([['name' => "Credit note {$note->number}", 'text' => "S\$29.43 against invoice {$invoice->number}: S\$29.43 off invoice {$invoice->number}", 'url' => null]]);

    // Pallet asked twice (a retry, a second listener): still one
    Extensions::collect(Extensions::RETURN_CREDITS, $return->fresh(), false);
    expect(CreditNote::where('invoice_uuid', $invoice->uuid)->count())->toBe(1);

    // a second return of the same order gets its own credit note, for what is left of the line
    $second = World::credit(World::returned($order, [[0, 2]], 0));
    $notes  = CreditNote::where('invoice_uuid', $invoice->uuid)->orderBy('id')->get();
    expect($notes)->toHaveCount(2)->and($notes[1]->total_amount)->toBe(2180)->and((int) $invoice->fresh()->balance)->toBe(6540 - 2943 - 2180)
        ->and($notes[1]->items)->toHaveCount(1);

    $view = OrderView::document($order->fresh());
    expect($view['credited'])->toBe(2943 + 2180)->and($view['state'])->toBe('part')->and($view['invoices'][0]['credited'])->toBe(2943 + 2180)
        ->and($view['credit_notes'][0])->toBe([
            'id'            => $note->public_id, 'uuid' => $note->uuid, 'number' => $note->number, 'date' => now()->toDateString(), 'total' => 2943, 'applied' => 2943, 'refund' => 0, 'refunded' => 0, 'kept' => 0,
            'refund_status' => null, 'refund_method' => null, 'invoice' => $invoice->number, 'invoice_id' => $invoice->public_id, 'return' => $return->number,
        ])
        ->and(collect(OrderView::timeline($order->fresh()))->pluck('action')->all())->toBe(["Invoice {$invoice->number} issued", "Credit note {$note->number} issued", "Credit note {$notes[1]->number} issued"])
        ->and(OrderView::timeline($order->fresh())[1])->toMatchArray(['kind' => 'ledger', 'id' => "ledger-credit-{$note->uuid}", 'why' => $return->number, 'meta' => ['credit_note' => $note->number, 'amount' => 2943]]);

    // all of it returned and credited: what is still owed is the restocking fee of the first return, with its tax
    World::credit(World::returned($order, [[0, 1]], 0));
    expect($invoice->fresh()->status)->toBe('sent')
        ->and(OrderView::row($order))->toMatchArray(['state' => 'part', 'balance' => 327])
        // and one more unit sent back after that has no invoiced unit left to credit
        ->and(World::preview(World::returned($order, [[0, 1]], 0)))->toBe([['name' => 'Ledger', 'text' => '1 returned unit was never invoiced or credited already, so no credit note covers them', 'url' => null]]);
});

test('a return settled as a refund pays back through the gateway that took the payment', function () {
    $order = World::order([['Part', 6, 1000, 9]]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    World::gatewayPayment($invoice, 6540, 'pay_order');
    expect($invoice->fresh()->status)->toBe('paid')->and(OrderView::document($order->fresh())['state'])->toBe('paid')
        ->and(OrderView::document($order->fresh())['invoices'][0]['can_pay'])->toBeFalse()
        ->and(collect(OrderView::timeline($order->fresh()))->pluck('action')->all())->toBe(["Invoice {$invoice->number} issued", "Invoice {$invoice->number} paid"]);

    $return = World::credit(World::returned($order, [[0, 3]], 10, 'refund'));
    $note   = CreditNote::where('invoice_uuid', $invoice->uuid)->first();
    expect([$note->total_amount, $note->applied_amount, $note->refund_amount, $note->refunded_amount, $note->refund_status, $note->refund_method])->toBe([2943, 0, 2943, 2943, 'refunded', 'gateway'])
        ->and(FakeGatewayDriver::$refunds)->toBe([['payment' => 'pay_order', 'amount' => 2943, 'credit_note' => $note->uuid, 'kind' => 'partial']])
        ->and(World::journals('credit_note_refund'))->toBe([['credit_note_refund', 'AR-DEFAULT', 'CASH-DEFAULT', 2943]])
        ->and(World::balance('AR-DEFAULT'))->toBe(0)
        ->and(World::balance('CASH-DEFAULT'))->toBe(6540 - 2943)
        ->and((int) data_get($invoice->fresh()->meta, 'refunded_amount'))->toBe(2943)
        ->and(data_get($return->meta, 'wrote.0.text'))->toBe("S\$29.43 against invoice {$invoice->number}: S\$29.43 refunded")
        ->and(OrderView::document($order->fresh())['credit_notes'][0])->toMatchArray(['refund' => 2943, 'refunded' => 2943, 'refund_status' => 'refunded', 'refund_method' => 'gateway']);
});

test('what a return’s card says of a refund: being made, refused by the gateway, or recorded to pay back by hand', function () {
    $paid = function (bool $viaGateway) {
        $order = World::order([['Part', 2, 1000, 0]]);
        World::ship($order);
        $invoice = World::invoicesOf($order)[0];
        $viaGateway ? World::gatewayPayment($invoice, 2000) : World::invoices()->recordPayment($invoice, 2000, ['payment_method' => 'cash']);

        return [$order, $invoice];
    };

    // the queue has not posted the gateway's refund yet
    World::$isSync     = false;
    [$order, $invoice] = $paid(true);
    $return            = World::credit(World::returned($order, [[0, 1]], 0, 'refund'));
    expect(data_get($return->meta, 'wrote.0.text'))->toBe("S\$10.00 against invoice {$invoice->number}: S\$10.00 being refunded");
    World::$isSync = true;

    // the gateway refuses
    FakeGatewayDriver::$refuses = true;
    [$order, $invoice]          = $paid(true);
    $return                     = World::credit(World::returned($order, [[0, 1]], 0, 'refund'));
    expect(data_get($return->meta, 'wrote.0.text'))->toBe("S\$10.00 against invoice {$invoice->number}: S\$10.00 to refund, which the payment gateway refused. Try again on the invoice in Ledger");
    FakeGatewayDriver::$refuses = false;

    // no gateway took the payment
    [$order, $invoice] = $paid(false);
    $return            = World::credit(World::returned($order, [[0, 1]], 0, 'refund'));
    expect(data_get($return->meta, 'wrote.0.text'))->toBe("S\$10.00 against invoice {$invoice->number}: S\$10.00 refunded (recorded, pay it back by hand)");

    // part owed, part paid: some comes off the invoice and the rest goes back
    $order = World::order([['Part', 2, 1000, 0]]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    World::invoices()->recordPayment($invoice, 1500, ['payment_method' => 'cash']);
    $return = World::credit(World::returned($order, [[0, 1]], 0, 'refund'));
    expect(data_get($return->meta, 'wrote.0.text'))->toBe("S\$10.00 against invoice {$invoice->number}: S\$5.00 off invoice {$invoice->number}, S\$5.00 refunded (recorded, pay it back by hand)");

    // a note that did nothing of the three says only what it is against
    $note = new CreditNote(['total_amount' => 0, 'applied_amount' => 0, 'refund_amount' => 0]);
    expect(ReturnCredits::sentence($note, $invoice, fn (int $amount) => "{$amount}c"))->toBe("0c against invoice {$invoice->number}");
});

test('settled as a credit note on a paid invoice, the money stays as the customer’s credit', function () {
    $order = World::order([['Part', 4, 1000, 9]]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    World::invoices()->recordPayment($invoice, 4360, ['payment_method' => 'bank_transfer']);

    $return = World::credit(World::returned($order, [[0, 1]], 0));
    $note   = CreditNote::where('invoice_uuid', $invoice->uuid)->first();
    expect([$note->total_amount, $note->refund_amount, $note->unapplied()])->toBe([1090, 0, 1090])
        ->and(FakeGatewayDriver::$refunds)->toBe([])
        ->and(data_get($return->meta, 'wrote.0.text'))->toBe("S\$10.90 against invoice {$invoice->number}: S\$10.90 kept as credit for the customer")
        ->and(OrderView::document($order->fresh())['credit_notes'][0]['kept'])->toBe(1090);
});

test('a return settled by replacement, or worth nothing, is no credit at all', function () {
    $order = World::order([['Part', 4, 1000, 0]]);
    World::ship($order);

    $replaced = World::returned($order, [[0, 1]], 0, 'replace');
    expect(World::preview($replaced))->toBe([]);
    expect(data_get(World::credit($replaced)->meta, 'wrote'))->toBeNull();

    // the whole value kept as a fee
    $nothing = World::returned($order, [[0, 1]], 100);
    expect(SalesReturns::figures($nothing)['total'])->toBe(0)->and(World::preview($nothing))->toBe([])
        ->and(data_get(World::credit($nothing)->meta, 'wrote'))->toBeNull();

    // asked to write before Pallet kept a credit on the return: nothing to go by
    $early = World::returned($order, [[0, 1]], 0);
    expect(ReturnCredits::credits($early, false))->toBe([])
        // and a return of an order that is gone
        ->and(ReturnCredits::credits(new SalesReturn(['sales_order_uuid' => 'gone']), true))->toBe([])
        ->and(CreditNote::count())->toBe(0);
});

test('an order with no invoice says so on the return, and Pallet credits it all the same', function () {
    World::setting('ledger.invoice-settings', ['pallet_auto_invoice' => false]);
    $order = World::order([['Part', 3, 1000, 9]]);
    World::ship($order);

    $return = World::returned($order, [[0, 1]]);
    expect(World::preview($return))->toBe([['name' => 'Ledger', 'text' => 'This order has no invoice in Ledger, so no credit note is written', 'url' => null]]);

    $return = World::credit($return);
    expect($return->credit_number)->not->toBeNull()
        ->and(data_get($return->meta, 'credits.0.total'))->toBe(981)
        ->and(data_get($return->meta, 'wrote.0.text'))->toBe('This order has no invoice in Ledger, so no credit note is written')
        ->and(CreditNote::count())->toBe(0);
});

test('units billed on several invoices are credited oldest invoice first, one credit note each', function () {
    $order = World::order([['Part', 6, 1000, 9]]);
    World::ship($order, [2]);
    World::ship($order->fresh(), [4]);
    [$first, $second] = World::invoicesOf($order)->all();
    expect([(int) $first->total_amount, (int) $second->total_amount])->toBe([2180, 4360]);

    $return = World::returned($order, [[0, 3]]);
    expect(array_column(World::preview($return), 'text'))->toBe(["Credit note for S\$19.62 against invoice {$first->number}", "Credit note for S\$9.81 against invoice {$second->number}"]);

    $return = World::credit($return);
    $notes  = CreditNote::with('items')->orderBy('id')->get();
    expect($notes)->toHaveCount(2)
        ->and($notes->pluck('invoice_uuid')->all())->toBe([$first->uuid, $second->uuid])
        // two of the three units and two thirds of the fee on the first, the rest on the second
        ->and($notes[0]->items->map(fn ($item) => [$item->description, $item->quantity, $item->amount, $item->tax_amount])->all())->toBe([['Part', 2, 2000, 180], ['Restocking fee', 1, -200, -18]])
        ->and($notes[1]->items->map(fn ($item) => [$item->description, $item->quantity, $item->amount, $item->tax_amount])->all())->toBe([['Part', 1, 1000, 90], ['Restocking fee', 1, -100, -9]])
        ->and((int) $notes->sum('total_amount'))->toBe(data_get($return->meta, 'credits.0.total'))
        // Pallet's number goes on the first; the second gets one of Ledger's
        ->and($notes[0]->number)->toBe($return->credit_number)->and($notes[1]->number)->not->toBe($return->credit_number)
        ->and(data_get($return->meta, 'wrote'))->toHaveCount(2)
        // the first invoice has no unit left to credit, and still owes its share of the fee
        ->and((int) $first->fresh()->balance)->toBe(218)
        ->and(OrderView::document($order->fresh())['state'])->toBe('part');

    // the next return finds no unit left on the first invoice and credits the second
    $next = World::credit(World::returned($order, [[0, 1]], 0));
    expect(CreditNote::orderBy('id')->get()->last()->invoice_uuid)->toBe($second->uuid)
        ->and(data_get($next->meta, 'wrote'))->toHaveCount(1);
});

test('units that were never invoiced, extra goods and lines without a price are left out of the credit note', function () {
    World::setting('ledger.invoice-settings', ['pallet_auto_invoice' => false]);
    $order = World::order([['Part', 5, 1000, 0], ['Other', 2, 500, 0]]);
    $part  = $order->items[0]->uuid;
    World::ship($order);
    // only two of the parts were ever invoiced
    $invoice = OrderInvoices::create($order->fresh(), null, [$part => 2]);

    $return = World::returned($order, [
        [0, 4],
        // came back in the box and was never on the order
        [null, 1, ['is_extra' => true]],
        // on the order, with nothing said of its price
        [1, 1, ['unit_price' => null]],
        // nothing received of it
        [1, 0],
    ], 0);
    expect(World::preview($return))->toBe([
        ['name' => 'Ledger', 'text' => "Credit note for S\$20.00 against invoice {$invoice->number}", 'url' => null],
        ['name' => 'Ledger', 'text' => '2 returned units were never invoiced or credited already, so no credit note covers them', 'url' => null],
    ]);

    $return = World::credit($return);
    $note   = CreditNote::with('items')->first();
    expect(CreditNote::count())->toBe(1)
        ->and($note->items->map(fn ($item) => [$item->description, $item->quantity, $item->amount])->all())->toBe([['Part', 2, 2000]])
        ->and(data_get($return->meta, 'wrote.1.text'))->toBe('2 returned units were never invoiced or credited already, so no credit note was written for them');
});

test('a cent of rounding goes on the last note so the credit comes to Pallet’s total', function () {
    $order = World::order([['A', 1, 105, 9], ['B', 1, 105, 9]]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    // each line's tax rounds to 9, and the two together to 19
    expect([(int) $invoice->subtotal, (int) $invoice->tax])->toBe([210, 19]);

    $return = World::returned($order, [[0, 1], [1, 1]], 0);
    expect(SalesReturns::figures($return))->toMatchArray(['net' => 210, 'tax' => 19, 'total' => 229]);

    World::credit($return);
    $note = CreditNote::with('items')->first();
    expect([$note->subtotal, $note->tax, $note->total_amount])->toBe([210, 19, 229])
        ->and($note->items->pluck('tax_amount')->all())->toBe([10, 9])
        // credited in full with nobody having paid: nothing is owed, and the order says so
        ->and($invoice->fresh()->status)->toBe('credited')
        ->and(OrderView::document($order->fresh()))->toMatchArray(['state' => 'credited', 'balance' => 0, 'credited' => 229])
        ->and(OrderView::row($order))->toMatchArray(['state' => 'credited', 'balance' => 0])
        // an invoice credited in full takes no more: a unit sent back after that is not covered
        ->and(World::preview(World::returned(World::order([['C', 1, 100, 0]]), [[0, 1]], 0)))->toBe([['name' => 'Ledger', 'text' => 'This order has no invoice in Ledger, so no credit note is written', 'url' => null]]);
    $again = SalesReturn::create(['company_uuid' => World::COMPANY, 'number' => 'RET-AGAIN', 'sales_order_uuid' => $order->uuid, 'status' => 'to_credit', 'settle_as' => 'credit_note', 'fee_percent' => 0, 'currency' => 'SGD']);
    Fleetbase\Pallet\Models\SalesReturnLine::create(['sales_return_uuid' => $again->uuid, 'sales_order_item_uuid' => $order->items[0]->uuid, 'received' => 1, 'reason' => 'damaged', 'condition' => 'opened', 'is_extra' => false, 'unit_price' => 105]);
    expect(World::preview($again))->toBe([['name' => 'Ledger', 'text' => '1 returned unit was never invoiced or credited already, so no credit note covers them', 'url' => null]]);
});

test('a credit note for a return never credits more than its invoice has left', function () {
    $order = World::order([['Part', 2, 1000, 9]]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    // goodwill given on the invoice in Ledger already: 2180 − 1500 leaves 680
    World::notes()->issue($invoice, ['lines' => [['description' => 'Goodwill', 'amount' => 1500]]]);

    $return = World::returned($order, [[0, 1]], 0);
    expect(World::preview($return))->toBe([['name' => 'Ledger', 'text' => "Credit note for S\$6.80 against invoice {$invoice->number}", 'url' => null]]);

    World::credit($return);
    $note = CreditNote::with('items')->orderBy('id')->get()->last();
    // the tax gives way first, then the goods
    expect([$note->subtotal, $note->tax, $note->total_amount])->toBe([680, 0, 680])
        ->and($invoice->fresh()->status)->toBe('credited')->and((int) $invoice->fresh()->balance)->toBe(0);
});

test('a credit note that cannot be issued is said on the return, and Pallet credits all the same', function () {
    $order = World::order([['Part', 2, 1000, 0]]);
    World::ship($order);
    $invoice = World::invoicesOf($order)[0];
    $failing = new PalletBridgeFailingNotes(app(Fleetbase\Ledger\Services\LedgerService::class), app(Fleetbase\Ledger\Services\PaymentService::class));
    Container::getInstance()->instance(CreditNoteService::class, $failing);

    PalletBridgeFailingNotes::$fails = new InvalidArgumentException('Part: only 0 can still be credited.');
    $return                          = World::credit(World::returned($order, [[0, 1]], 0));
    expect(data_get($return->meta, 'wrote'))->toBe([['name' => 'Ledger', 'text' => "No credit note was written against {$invoice->number}: Part: only 0 can still be credited.", 'url' => null]])
        ->and($return->credit_number)->not->toBeNull();

    // anything else is not shown to the person at the returns desk
    PalletBridgeFailingNotes::$fails = new RuntimeException('SQLSTATE[HY000]: database is locked');
    $return                          = World::credit(World::returned($order, [[0, 1]], 0));
    expect(data_get($return->meta, 'wrote.0.text'))->toBe("No credit note was written against {$invoice->number}: something went wrong. Issue it on the invoice in Ledger")
        ->and(World::logged('error'))->toBe(['[Ledger] No credit note for a Pallet return.', '[Ledger] No credit note for a Pallet return.'])
        ->and(CreditNote::count())->toBe(0);
});

test('Ledger’s invoice settings say Pallet is installed, so the console offers the switch', function () {
    expect(World::json((new SettingController())->getInvoiceSettings()))->toMatchArray(['hasPallet' => true]);
});
