<?php

/*
 * Stand-ins for the parts of Pallet that Ledger's bridge (server/src/Support/Pallet) touches, for
 * Ledger's own suite, where Pallet is not installed. Each has the name, the table and the method
 * signatures of the real one in fleetbase/pallet (server/src/Models, server/src/Support), and only
 * what the bridge reads or calls.
 *
 * Loaded by PalletWorld, and only while Pallet itself is absent: beside the real Pallet (the combined
 * lab that runs LedgerPalletBridgeTest and LedgerCreditNotesTest) these are never defined.
 *
 * What is a copy and what is simpler than the real thing:
 *   - Extensions: the registry as it is (add, all, get, collect, keyed, forget), without reporting a listener that throws.
 *   - Selling::net() and Selling::totals(): the same arithmetic. Selling::line(): the same, without units closed short.
 *   - PurchaseDocument::money(): the same formatting for the currencies the tests use.
 *   - PalletSettings::currency(): what a test sets.
 *   - SalesReturns::figures(): the same shape, priced from what a return's lines say (received units at
 *     their unit price, the return's fee percent on goods simply not wanted, tax at the order line's
 *     rate). The real one reads inspection results; the bridge only reads the figures.
 */

namespace Fleetbase\Pallet\Models {
    use Fleetbase\Casts\Json;
    use Fleetbase\Models\Model;
    use Fleetbase\Traits\HasPublicId;
    use Fleetbase\Traits\HasUuid;
    use Illuminate\Database\Eloquent\Relations\BelongsTo;
    use Illuminate\Database\Eloquent\Relations\HasMany;

    class Product extends Model
    {
        use HasUuid;

        protected $table = 'pallet_products';

        protected $guarded = [];
    }

    class ProductVariant extends Model
    {
        use HasUuid;

        protected $table = 'pallet_product_variants';

        protected $guarded = [];
    }

    class SalesOrder extends Model
    {
        use HasUuid;
        use HasPublicId;

        protected $table = 'pallet_sales_orders';

        protected $publicIdType = 'sales_order';

        protected $guarded = [];

        protected $casts = ['meta' => Json::class];

        public function items(): HasMany
        {
            return $this->hasMany(SalesOrderItem::class, 'sales_order_uuid', 'uuid');
        }
    }

    class SalesOrderItem extends Model
    {
        use HasUuid;

        protected $table = 'pallet_sales_order_items';

        protected $guarded = [];

        protected $casts = ['meta' => Json::class];

        public function product(): BelongsTo
        {
            return $this->belongsTo(Product::class, 'product_uuid', 'uuid');
        }

        public function variant(): BelongsTo
        {
            return $this->belongsTo(ProductVariant::class, 'variant_uuid', 'uuid');
        }
    }

    class Shipment extends Model
    {
        use HasUuid;

        protected $table = 'pallet_shipments';

        protected $guarded = [];

        protected $casts = ['meta' => Json::class];
    }

    class Package extends Model
    {
        use HasUuid;

        protected $table = 'pallet_packages';

        protected $guarded = [];
    }

    class PackageItem extends Model
    {
        use HasUuid;

        protected $table = 'pallet_package_items';

        protected $guarded = [];

        protected $casts = ['quantity' => 'integer'];
    }

    class SalesReturn extends Model
    {
        use HasUuid;
        use HasPublicId;

        protected $table = 'pallet_sales_returns';

        protected $publicIdType = 'sales_return';

        protected $guarded = [];

        protected $casts = ['fee_percent' => 'float', 'meta' => Json::class];

        public function lines(): HasMany
        {
            return $this->hasMany(SalesReturnLine::class, 'sales_return_uuid', 'uuid')->orderBy('id');
        }
    }

    class SalesReturnLine extends Model
    {
        use HasUuid;

        protected $table = 'pallet_sales_return_lines';

        protected $guarded = [];

        protected $casts = ['received' => 'integer', 'is_extra' => 'boolean', 'is_credited' => 'boolean', 'unit_price' => 'float'];

        public function item(): BelongsTo
        {
            return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_uuid', 'uuid');
        }
    }
}

namespace Fleetbase\Pallet\Support {
    use Fleetbase\Pallet\Models\SalesOrderItem;
    use Fleetbase\Pallet\Models\SalesReturn;
    use Illuminate\Support\Collection;

    class Extensions
    {
        public const SHIPMENT_EVENTS = 'sales.shipment_events';
        public const RETURN_CREDITS  = 'sales.return_credits';
        public const SALES_ROWS      = 'sales.rows';
        public const SALES_DOCUMENT  = 'sales.document';
        public const SALES_TIMELINE  = 'sales.timeline';
        public const SALES_EXPORT    = 'sales.export';

        protected static array $added = [];

        public static function add(string $place, string $key, mixed $what): void
        {
            static::$added[$place][$key] = $what;
        }

        public static function all(string $place): array
        {
            return static::$added[$place] ?? [];
        }

        public static function get(string $place, ?string $key): mixed
        {
            return $key === null ? null : (static::$added[$place][$key] ?? null);
        }

        public static function collect(string $place, mixed ...$args): Collection
        {
            return collect(static::all($place))->flatMap(fn ($what) => $what instanceof \Closure ? ($what(...$args) ?? []) : (array) $what)->values();
        }

        public static function keyed(string $place, mixed ...$args): array
        {
            return array_map(fn ($what) => $what(...$args), static::all($place));
        }

        public static function forget(?string $place = null): void
        {
            $place ? static::$added[$place] = [] : static::$added = [];
        }
    }

    class Selling
    {
        public static function totals(iterable $lines, float|int|null $shipping = 0): array
        {
            $gross = $net = $units = 0;
            $taxes = [];
            foreach ($lines as $line) {
                $whole = (int) round((int) data_get($line, 'quantity', 0) * (float) data_get($line, 'unit_price', 0));
                $kept  = self::net($line);
                $gross += $whole;
                $net += $kept;
                $units += (int) data_get($line, 'quantity', 0);
                $rate = (float) data_get($line, 'tax_rate', 0);
                if ($rate > 0) {
                    $name         = data_get($line, 'tax_name') ?: "Tax {$rate}%";
                    $taxes[$name] = ['name' => $name, 'rate' => $rate, 'base' => ($taxes[$name]['base'] ?? 0) + $kept];
                }
            }
            $shipping = (int) round((float) $shipping);
            if ($shipping > 0 && $taxes) {
                $most = collect($taxes)->sortByDesc('base')->keys()->first();
                $taxes[$most]['base'] += $shipping;
            }
            $taxes = array_map(fn ($tax) => $tax + ['amount' => (int) round($tax['base'] * $tax['rate'] / 100)], array_values($taxes));
            $tax   = array_sum(array_column($taxes, 'amount'));

            return ['units' => $units, 'subtotal' => $gross, 'discounts' => $gross - $net, 'net' => $net, 'shipping' => $shipping, 'taxes' => $taxes, 'tax' => $tax, 'total' => $net + $shipping + $tax];
        }

        public static function net(mixed $line): int
        {
            return (int) round((int) data_get($line, 'quantity', 0) * (float) data_get($line, 'unit_price', 0) * (1 - min(100, max(0, (float) data_get($line, 'discount', 0))) / 100));
        }

        public static function line(SalesOrderItem $item): array
        {
            return [
                'uuid'     => $item->uuid, 'product_uuid' => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'name' => trim(($item->product?->name ?? $item->sku ?? 'A line') . ($item->variant ? " · {$item->variant->name}" : '')), 'sku' => $item->variant?->sku ?: ($item->product?->sku ?? $item->sku),
                'quantity' => (int) $item->quantity, 'unit_price' => $item->unit_price === null ? null : (float) $item->unit_price, 'discount' => (float) $item->discount, 'tax_name' => $item->tax_name, 'tax_rate' => (float) $item->tax_rate,
            ];
        }
    }

    class PalletSettings
    {
        public static string $currency = 'USD';

        public static function currency(?string $companyUuid = null): string
        {
            return static::$currency;
        }
    }

    class PurchaseDocument
    {
        private const WHOLE   = ['JPY', 'KRW', 'VND'];
        private const SYMBOLS = ['USD' => '$', 'SGD' => 'S$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥'];

        public static function money(?float $minor, ?string $currency, int $extra = 0): string
        {
            if ($minor === null) {
                return '—';
            }
            $currency = strtoupper($currency ?: PalletSettings::currency());
            $places   = in_array($currency, self::WHOLE, true) ? 0 : 2;
            $amount   = $minor / (10 ** $places);

            return ($amount < 0 ? '−' : '') . (self::SYMBOLS[$currency] ?? "{$currency} ") . number_format(abs($amount), $places);
        }
    }

    class SalesReturns
    {
        public static function figures(SalesReturn $return, array $waived = []): array
        {
            $return->loadMissing(['lines.item']);
            $taxes = [];
            $lines = $return->lines->map(function ($line) use ($return, &$taxes) {
                if ($line->is_credited) {
                    return null;
                }
                $units  = (int) $line->received;
                $value  = $line->is_extra || $line->unit_price === null ? null : (int) round($line->unit_price * $units);
                $isFree = !($line->reason === 'not_needed' && $line->condition === 'unopened');
                $fee    = $value === null || $isFree ? 0 : (int) round($value * (float) $return->fee_percent / 100);
                $credit = $value === null ? null : $value - $fee;
                $rate   = (float) $line->item?->tax_rate;
                if ($credit && $rate > 0) {
                    $tax         = $line->item->tax_name ?: "Tax {$rate}%";
                    $taxes[$tax] = ['name' => $tax, 'rate' => $rate, 'base' => ($taxes[$tax]['base'] ?? 0) + $credit];
                }

                return ['uuid' => $line->uuid, 'product' => null, 'units' => $units, 'unit_price' => $line->is_extra ? null : $line->unit_price, 'value' => $value, 'fee' => $fee, 'is_waived' => $isFree, 'can_charge' => $value !== null && (float) $return->fee_percent > 0, 'credit' => $credit, 'is_extra' => (bool) $line->is_extra];
            })->filter()->values();
            $taxes = array_map(fn ($tax) => $tax + ['amount' => (int) round($tax['base'] * $tax['rate'] / 100)], array_values($taxes));
            $net   = (int) $lines->sum('credit');
            $tax   = (int) array_sum(array_column($taxes, 'amount'));

            return ['lines' => $lines->all(), 'units' => (int) $lines->where('is_extra', false)->sum('units'), 'value' => (int) $lines->sum('value'), 'fee' => (int) $lines->sum('fee'), 'net' => $net, 'taxes' => $taxes, 'tax' => $tax, 'total' => $net + $tax, 'number' => 'CN-' . now()->format('Y') . '-' . str_pad((string) (SalesReturn::whereNotNull('credit_number')->count() + 1), 4, '0', STR_PAD_LEFT)];
        }
    }
}
