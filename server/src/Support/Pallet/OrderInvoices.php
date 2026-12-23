<?php

namespace Fleetbase\Ledger\Support\Pallet;

use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PackageItem;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\Selling;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Invoices of Pallet sales orders.
 *
 * An invoice bills units of the order's lines that no other invoice of the order has billed: the units
 * of a shipment when it ships, or everything ordered and not billed yet when somebody asks. Prices,
 * discounts and tax are the order's own at that moment, in its currency, for its customer; the order's
 * shipping charge goes on its first invoice. Figures are worked out on the running total of each line
 * and each tax, so the invoices of an order that ships in parts add up to the order to the last unit.
 */
class OrderInvoices
{
    /** Pallet says a shipment shipped, was delivered or was undone. */
    public static function shipment(Shipment $shipment, string $event): void
    {
        if ($event === 'shipped') {
            $order = SalesOrder::where('uuid', $shipment->sales_order_uuid)->first();
            if ($order && Extension::isAutomatic($order->company_uuid) && static::isOwnChannel($order)) {
                static::create($order, $shipment);
            }
        }
        if ($event === 'undone') {
            static::undo($shipment);
        }
    }

    public static function isOwnChannel(SalesOrder $order): bool
    {
        return in_array($order->channel ?: 'manual', Extension::OWN_CHANNELS, true);
    }

    /** Every invoice of an order, oldest first. */
    public static function of(SalesOrder $order, bool $withVoid = true): Collection
    {
        return Invoice::withoutEagerLoads()->where('company_uuid', $order->company_uuid)->where('subject_type', Extension::SUBJECT)->where('subject_uuid', $order->uuid)
            ->when(!$withVoid, fn ($query) => $query->whereNotIn('status', InvoiceEvents::VOID_STATUSES))->orderBy('id')->get();
    }

    /**
     * The lines an invoice made now would carry, and what they come to.
     *
     * @param array<string, int>|null $units units to bill per order line (a shipment's); null bills all that is ordered and not billed
     *
     * @return array{lines: array<int, array<string, mixed>>, units: int, subtotal: int, tax: int, total: int, has_shipping: bool}
     */
    public static function draft(SalesOrder $order, ?array $units = null): array
    {
        $order->loadMissing(['items.product', 'items.variant']);
        $before  = static::billed($order);
        $lines   = $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(fn ($item) => Selling::line($item))->values();
        $whole   = Selling::totals($lines, $order->shipping);
        $most    = collect($whole['taxes'])->sortByDesc('base')->first();
        $group   = fn (array $line) => (float) $line['tax_rate'] > 0 ? ($line['tax_name'] ?: "Tax {$line['tax_rate']}%") : null;
        $net     = fn (array $line, int $count) => Selling::net(['quantity' => $count] + $line);
        $taxOf   = function (array $counts, bool $withShipping) use ($lines, $whole, $most, $group, $net) {
            $base = [];
            foreach ($lines as $line) {
                if ($name = $group($line)) {
                    $base[$name] = ['rate' => (float) $line['tax_rate'], 'base' => ($base[$name]['base'] ?? 0) + $net($line, $counts[$line['uuid']] ?? 0)];
                }
            }
            if ($withShipping && $most && isset($base[$most['name']])) {
                $base[$most['name']]['base'] += (int) $whole['shipping'];
            }

            return array_map(fn ($one) => (int) round($one['base'] * $one['rate'] / 100), $base);
        };
        $shipsNow = (int) $whole['shipping'] > 0 && !$before['has_shipping'];
        $after    = $before['units'];
        $made     = [];
        foreach ($lines as $line) {
            $had  = (int) ($before['units'][$line['uuid']] ?? 0);
            $left = max(0, (int) $line['quantity'] - $had);
            $take = $units === null ? $left : min($left, max(0, (int) ($units[$line['uuid']] ?? 0)));
            if ($take < 1) {
                continue;
            }
            $after[$line['uuid']] = $had + $take;
            $rate                 = (float) $line['tax_rate'];
            $discount             = (float) $line['discount'];
            $made[]               = [
                'description' => $line['name'] . ($discount > 0 ? ' (less ' . rtrim(rtrim(number_format($discount, 2, '.', ''), '0'), '.') . '%)' : ''),
                'quantity'    => $take,
                'unit_price'  => (int) round((float) $line['unit_price'] * (1 - min(100, max(0, $discount)) / 100)),
                'amount'      => max(0, $net($line, $had + $take) - $net($line, $had)),
                'tax_rate'    => $rate,
                'tax_amount'  => 0,
                'group'       => $group($line),
                'meta'        => ['sales_order_item_uuid' => $line['uuid'], 'sku' => $line['sku'], 'list_price' => $line['unit_price'], 'discount' => $discount, 'tax_name' => $line['tax_name']],
            ];
        }
        if ($made && $shipsNow) {
            $made[] = [
                'description' => 'Shipping', 'quantity' => 1, 'unit_price' => (int) $whole['shipping'], 'amount' => (int) $whole['shipping'], 'tax_rate' => (float) ($most['rate'] ?? 0), 'tax_amount' => 0,
                'group'       => $most['name'] ?? null, 'meta' => ['kind' => 'shipping'],
            ];
        }
        // each tax is what its running total grew by, spread over this invoice's lines of that tax
        $was = $taxOf($before['units'], $before['has_shipping']);
        $now = $taxOf($after, $before['has_shipping'] || ($made && $shipsNow));
        foreach ($now as $name => $amount) {
            $grew = max(0, $amount - ($was[$name] ?? 0));
            $mine = array_keys(array_filter($made, fn ($line) => $line['group'] === $name));
            $base = array_sum(array_map(fn ($at) => $made[$at]['amount'], $mine));
            $put  = 0;
            foreach ($mine as $at) {
                $made[$at]['tax_amount'] = $base > 0 ? (int) floor($grew * $made[$at]['amount'] / $base) : 0;
                $put += $made[$at]['tax_amount'];
            }
            // the cents that rounding left over go on the largest line
            if ($mine && $grew - $put !== 0) {
                usort($mine, fn ($a, $b) => $made[$b]['amount'] <=> $made[$a]['amount']);
                $made[$mine[0]]['tax_amount'] += $grew - $put;
            }
        }
        $made = array_map(fn ($line) => array_diff_key($line, ['group' => 1]), $made);

        return [
            'lines'        => $made,
            'units'        => (int) array_sum(array_map(fn ($line) => isset($line['meta']['sales_order_item_uuid']) ? $line['quantity'] : 0, $made)),
            'subtotal'     => (int) array_sum(array_column($made, 'amount')),
            'tax'          => (int) array_sum(array_column($made, 'tax_amount')),
            'total'        => (int) array_sum(array_column($made, 'amount')) + (int) array_sum(array_column($made, 'tax_amount')),
            'has_shipping' => (bool) ($made && $shipsNow),
        ];
    }

    /** Why an invoice cannot be made for an order by hand right now, or null. */
    public static function refusal(SalesOrder $order): ?string
    {
        $number = $order->order_number ?: $order->public_id;

        return match (true) {
            // sold, and paid for, where it came from: billing it here would charge the customer twice
            !static::isOwnChannel($order)      => "{$number} was sold through {$order->channel}, which billed it. Ledger does not invoice it.",
            $order->status === 'draft'         => "{$number} is a draft. Place it first.",
            $order->status === 'cancelled'     => "{$number} is cancelled.",
            static::draft($order)['total'] < 1 => static::of($order, false)->isEmpty() ? "{$number} has nothing to charge." : "Everything on {$number} is invoiced already.",
            default                            => null,
        };
    }

    /**
     * Makes the invoice: for a shipment's units, for the units given per order line, or (neither) for
     * everything not billed yet.
     * Returns null when there is nothing to bill, and the invoice already made for a shipment.
     */
    public static function create(SalesOrder $order, ?Shipment $shipment = null, ?array $units = null): ?Invoice
    {
        $invoice = DB::transaction(function () use ($order, $shipment, $units) {
            // one at a time per order, so two events never bill the same units
            $order = SalesOrder::where('uuid', $order->uuid)->lockForUpdate()->firstOrFail();
            if ($shipment && ($made = static::forShipment($shipment))) {
                return $made;
            }
            $draft = static::draft($order, $units ?? ($shipment ? static::unitsOf($order, $shipment) : null));
            if (!$draft['lines'] || $draft['total'] < 1) {
                return null;
            }
            $number  = $order->order_number ?: $order->public_id;
            $invoice = Invoice::create([
                'company_uuid'  => $order->company_uuid,
                'customer_uuid' => $order->customer_uuid,
                'customer_type' => $order->customer_uuid ? \Fleetbase\FleetOps\Models\Contact::class : null,
                'subject_type'  => Extension::SUBJECT,
                'subject_uuid'  => $order->uuid,
                'date'          => now(),
                'currency'      => $order->currency ?: PalletSettings::currency($order->company_uuid),
                'status'        => 'draft',
                'meta'          => ['source' => ['type' => Extension::SUBJECT, 'uuid' => $order->uuid, 'id' => $order->public_id, 'number' => $number], 'pallet' => array_filter(['sales_order_uuid' => $order->uuid, 'order_number' => $number, 'customer_po' => $order->customer_reference_code, 'shipment_uuid' => $shipment?->uuid, 'shipment_number' => $shipment?->number])],
            ]);
            foreach ($draft['lines'] as $line) {
                InvoiceItem::create(['invoice_uuid' => $invoice->uuid] + $line);
            }
            $invoice->calculateTotals();
            $invoice->save();

            // as for an invoice made in Ledger: the sale is revenue from the moment it is invoiced
            app(InvoiceService::class)->recogniseRevenue($invoice);
            event(new InvoiceSaved($invoice, true));
            // the goods are out or asked for, so the invoice is issued: it counts as owed and its pay page opens
            $invoice->markAsSent();

            return $invoice;
        });

        // whether it is also emailed is Ledger's own setting; a failure there never undoes the invoice
        return $invoice && $invoice->wasRecentlyCreated ? app(InvoiceService::class)->autoSendOnCreation($invoice) : $invoice;
    }

    /** A shipment that was undone: its invoice is voided while nobody has paid or credited it; otherwise it is marked for somebody to look at. */
    public static function undo(Shipment $shipment): void
    {
        $invoice = static::forShipment($shipment);
        if (!$invoice || InvoiceEvents::isVoidStatus($invoice->status)) {
            return;
        }
        try {
            app(InvoiceService::class)->void($invoice, "Shipment {$shipment->number} was undone");
        } catch (\InvalidArgumentException $kept) {
            $invoice->updateMeta(['pallet' => array_merge((array) data_get($invoice->meta, 'pallet', []), ['shipment_undone_at' => now()->toIso8601String(), 'kept_because' => $kept->getMessage()])]);
            Log::channel('ledger')->warning('[Ledger] A Pallet shipment was undone but its invoice has money or credit against it.', ['invoice_uuid' => $invoice->uuid, 'shipment_uuid' => $shipment->uuid]);
        }
    }

    public static function forShipment(Shipment $shipment): ?Invoice
    {
        return Invoice::withoutEagerLoads()->withTrashed()->where('subject_type', Extension::SUBJECT)->where('subject_uuid', $shipment->sales_order_uuid)->where('meta->pallet->shipment_uuid', $shipment->uuid)->orderBy('id')->first();
    }

    /**
     * What the order's invoices have billed so far: units per order line, and whether shipping is on one.
     *
     * @return array{units: array<string, int>, has_shipping: bool}
     */
    public static function billed(SalesOrder $order): array
    {
        $items = InvoiceItem::whereIn('invoice_uuid', static::of($order, false)->pluck('uuid'))->get();
        $units = [];
        foreach ($items as $item) {
            if ($line = data_get($item->meta, 'sales_order_item_uuid')) {
                $units[$line] = ($units[$line] ?? 0) + (int) $item->quantity;
            }
        }

        return ['units' => $units, 'has_shipping' => $items->contains(fn ($item) => data_get($item->meta, 'kind') === 'shipping')];
    }

    /** Units of a shipment by the order line they ship for. */
    protected static function unitsOf(SalesOrder $order, Shipment $shipment): array
    {
        $order->loadMissing('items');
        $units = [];
        foreach (PackageItem::whereIn('package_uuid', Package::where('shipment_uuid', $shipment->uuid)->pluck('uuid'))->get() as $item) {
            $line = $item->sales_order_item_uuid ?? $order->items->first(fn ($one) => $one->product_uuid === $item->product_uuid && $one->variant_uuid === $item->variant_uuid)?->uuid;
            if ($line) {
                $units[$line] = ($units[$line] ?? 0) + (int) $item->quantity;
            }
        }

        return $units;
    }
}
