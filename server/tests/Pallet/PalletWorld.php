<?php

namespace Fleetbase\Ledger\Tests\Pallet;

use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Support\Pallet\Extension;
use Fleetbase\Ledger\Tests\CreditNotes\CreditNoteWorld;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PackageItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductVariant;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\SalesReturnLine;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\SalesReturns;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;

/**
 * Ledger's bridge to Pallet, in Ledger's own suite: everything CreditNoteWorld gives (Ledger's real
 * migrations and services) plus stand-ins for the Pallet classes the bridge touches (PalletDoubles),
 * their tables, and Ledger registered on Pallet's extension points the way its provider does it.
 *
 * `tell()` and `credit()` do what Pallet's Shipping::tell() and SalesReturns::credit() do around the
 * extension points, so a test drives the bridge through them as Pallet would.
 */
class PalletWorld extends CreditNoteWorld
{
    public static int $counter = 0;

    public static function boot(): void
    {
        parent::boot();

        // Beside the real Pallet these stand-ins are never defined.
        if (!class_exists(Extensions::class)) {
            require_once __DIR__ . '/PalletDoubles.php';
        }
        static::palletSchema();
        static::$counter          = 0;
        PalletSettings::$currency = 'USD';
        Extensions::forget();
        Extension::flush();
        Extension::register();
    }

    public static function tearDown(): void
    {
        Extensions::forget();
        parent::tearDown();
    }

    /**
     * A confirmed sales order: `[name, quantity, unit price, tax rate, discount %, tax name]` a line
     * (the last three optional).
     */
    public static function order(array $lines = [['Part', 6, 1000, 9]], array $more = []): SalesOrder
    {
        $n     = ++static::$counter;
        $order = SalesOrder::create($more + ['company_uuid' => static::COMPANY, 'customer_uuid' => (string) Str::uuid(), 'currency' => 'SGD', 'status' => 'confirmed', 'order_number' => 'SO-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT)]);
        foreach ($lines as $at => $line) {
            $product = Product::create(['name' => $line[0], 'sku' => 'SKU-' . $n . '-' . $at]);
            SalesOrderItem::create(['sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'position' => $at, 'quantity' => $line[1], 'unit_price' => $line[2], 'tax_rate' => $line[3] ?? 0, 'discount' => $line[4] ?? 0, 'tax_name' => $line[5] ?? null]);
        }

        return $order->fresh('items');
    }

    /** A variant on an order line, as a product with sizes has. */
    public static function variant(SalesOrderItem $item, string $name, ?string $sku = null): ProductVariant
    {
        $variant = ProductVariant::create(['name' => $name, 'sku' => $sku]);
        $item->update(['variant_uuid' => $variant->uuid]);

        return $variant;
    }

    /**
     * A shipment of an order with its cartons packed: units per order line, by position (default all of
     * every line). `$isLinked` false packs them the older way, by product and not by order line.
     */
    public static function shipment(SalesOrder $order, ?array $units = null, bool $isLinked = true): Shipment
    {
        $n        = ++static::$counter;
        $shipment = Shipment::create(['company_uuid' => $order->company_uuid, 'sales_order_uuid' => $order->uuid, 'number' => 'SHP-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'status' => 'shipped']);
        $package  = Package::create(['company_uuid' => $order->company_uuid, 'sales_order_uuid' => $order->uuid, 'shipment_uuid' => $shipment->uuid]);
        foreach ($order->items()->orderBy('position')->get() as $at => $item) {
            $count = $units === null ? (int) $item->quantity : (int) ($units[$at] ?? 0);
            if ($count > 0) {
                PackageItem::create(['package_uuid' => $package->uuid, 'sales_order_item_uuid' => $isLinked ? $item->uuid : null, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'quantity' => $count]);
            }
        }

        return $shipment;
    }

    /** Pallet's Shipping::tell(): everybody listening hears what happened to a shipment. */
    public static function tell(Shipment $shipment, string $event): void
    {
        foreach (Extensions::all(Extensions::SHIPMENT_EVENTS) as $listener) {
            $listener($shipment, $event);
        }
    }

    /** Ship all of an order (or the units given per line) and say so. */
    public static function ship(SalesOrder $order, ?array $units = null): Shipment
    {
        $shipment = static::shipment($order, $units);
        static::tell($shipment, 'shipped');

        return $shipment;
    }

    /** The invoices of an order with their lines, oldest first. */
    public static function invoicesOf(SalesOrder $order): Collection
    {
        return Invoice::with('items')->where('subject_uuid', $order->uuid)->orderBy('id')->get();
    }

    /**
     * A return of an order, received and inspected, waiting to be credited: `[line position, units]`
     * a line, with more to say per line after that (`reason`, `condition`, `is_extra`, `unit_price`).
     * Goods come back unopened and not needed unless a line says otherwise, so the fee applies.
     */
    public static function returned(SalesOrder $order, array $lines, float $feePercent = 10, string $settleAs = 'credit_note'): SalesReturn
    {
        $n      = ++static::$counter;
        $items  = $order->items()->orderBy('position')->get();
        $return = SalesReturn::create(['company_uuid' => $order->company_uuid, 'number' => 'RET-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), 'sales_order_uuid' => $order->uuid, 'status' => 'to_credit', 'settle_as' => $settleAs, 'fee_percent' => $feePercent, 'currency' => $order->currency]);
        foreach ($lines as $line) {
            $item = $line[0] === null ? null : $items[$line[0]];
            SalesReturnLine::create(($line[2] ?? []) + ['sales_return_uuid' => $return->uuid, 'sales_order_item_uuid' => $item?->uuid, 'received' => $line[1], 'reason' => 'not_needed', 'condition' => 'unopened', 'is_extra' => false, 'unit_price' => $item ? (float) $item->unit_price * (1 - (float) $item->discount / 100) : null]);
        }

        return $return->fresh('lines');
    }

    /** What Pallet shows before anybody credits a return: what each extension would write. */
    public static function preview(SalesReturn $return): array
    {
        return Extensions::collect(Extensions::RETURN_CREDITS, $return->fresh(), true)->all();
    }

    /**
     * Pallet's SalesReturns::credit(): the return keeps what was credited (`meta.credits`), its lines are
     * marked, and every extension is asked to write its part, which the return keeps too (`meta.wrote`).
     */
    public static function credit(SalesReturn $return, ?string $how = null): SalesReturn
    {
        $return = $return->fresh('lines');
        $how ??= $return->settle_as;
        $sum    = SalesReturns::figures($return);
        $made   = ['how' => $how, 'number' => $how === 'replace' ? null : $sum['number'], 'units' => $sum['units'], 'net' => $sum['net'], 'fee' => $sum['fee'], 'taxes' => $sum['taxes'], 'tax' => $sum['tax'], 'total' => $how === 'replace' ? 0 : $sum['total'], 'lines' => $sum['lines'], 'at' => now()->toIso8601String(), 'by' => session('user')];
        $return->lines->each->update(['is_credited' => true]);
        $return->update(['settle_as' => $how, 'credit_number' => $made['number'] ?? $return->credit_number, 'status' => 'credited', 'meta' => array_merge((array) $return->meta, ['credits' => array_merge((array) data_get($return->meta, 'credits'), [$made])])]);
        $wrote = Extensions::collect(Extensions::RETURN_CREDITS, $return->fresh(), false)->values()->all();
        if ($wrote) {
            $return->update(['meta' => array_merge((array) $return->meta, ['wrote' => $wrote])]);
        }

        return $return->fresh('lines');
    }

    protected static function palletSchema(): void
    {
        $schema = static::$capsule->getConnection('testing')->getSchemaBuilder();
        $tables = [
            'pallet_products'           => ['name', 'sku'],
            'pallet_product_variants'   => ['name', 'sku'],
            'pallet_sales_orders'       => ['public_id', 'company_uuid', 'customer_uuid', 'order_number', 'status', 'channel', 'currency', 'shipping', 'customer_reference_code', 'meta'],
            'pallet_sales_order_items'  => ['sales_order_uuid', 'product_uuid', 'variant_uuid', 'sku', 'position', 'quantity', 'unit_price', 'discount', 'tax_name', 'tax_rate', 'meta'],
            'pallet_shipments'          => ['company_uuid', 'sales_order_uuid', 'number', 'status', 'meta'],
            'pallet_packages'           => ['company_uuid', 'sales_order_uuid', 'shipment_uuid'],
            'pallet_package_items'      => ['package_uuid', 'sales_order_item_uuid', 'product_uuid', 'variant_uuid', 'quantity'],
            'pallet_sales_returns'      => ['public_id', 'company_uuid', 'number', 'sales_order_uuid', 'status', 'settle_as', 'fee_percent', 'currency', 'credit_number', 'meta'],
            'pallet_sales_return_lines' => ['sales_return_uuid', 'sales_order_item_uuid', 'received', 'reason', 'condition', 'is_extra', 'is_credited', 'unit_price'],
        ];
        foreach ($tables as $name => $columns) {
            $schema->create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                $table->string('uuid')->unique();
                array_map(fn ($column) => $table->text($column)->nullable(), $columns);
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }
}
