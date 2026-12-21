<?php

namespace Fleetbase\Ledger\Support;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Builder;

/**
 * Delivered orders nobody has billed yet. Storefront orders are paid for when they are placed, so
 * they are never among them, and neither is one somebody marked as not billable.
 */
class OrderBilling
{
    /** An order's meta key that keeps it out of the list. */
    public const NOT_BILLABLE = 'ledger_not_billable';

    /** Statuses of an invoice that does not count as billing its orders. */
    private const CLOSED = ['void', 'voided', 'cancelled', 'canceled'];

    /** @param array{query?: ?string, customer?: ?string} $filters */
    public static function waiting(string $companyUuid, array $filters = []): Builder
    {
        $query = trim((string) ($filters['query'] ?? ''));

        return Order::query()
            ->where('orders.company_uuid', $companyUuid)
            ->where('orders.status', 'completed')
            ->where(fn ($orders) => $orders->whereNull('orders.type')->orWhere('orders.type', '!=', 'storefront'))
            ->whereNull('orders.meta->storefront_id')
            ->whereNull('orders.meta->' . self::NOT_BILLABLE)
            ->whereNotIn('orders.uuid', self::billedByInvoice()->select('order_uuid'))
            ->whereNotIn('orders.uuid', self::billedByLine()->select('order_uuid'))
            ->when($filters['customer'] ?? null, fn ($orders, $customer) => $orders->where('orders.customer_uuid', $customer))
            ->when($query !== '', fn ($orders) => $orders->where(function ($search) use ($query) {
                $like = '%' . addcslashes($query, '%_\\') . '%';
                $search->where('orders.public_id', 'like', $like)
                    ->orWhere('orders.internal_id', 'like', $like)
                    ->orWhereHas('trackingNumber', fn ($tracking) => $tracking->where('tracking_number', 'like', $like))
                    ->orWhereHasMorph('customer', [\Fleetbase\FleetOps\Models\Contact::class, \Fleetbase\FleetOps\Models\Vendor::class], fn ($customer) => $customer->where('name', 'like', $like))
                    ->orWhereHas('payload.dropoff', fn ($place) => $place->where('street1', 'like', $like)->orWhere('name', 'like', $like));
            }));
    }

    public static function isBilled(Order $order): bool
    {
        return self::billedByInvoice()->where('order_uuid', $order->uuid)->exists() || self::billedByLine()->where('order_uuid', $order->uuid)->exists();
    }

    /** What to call an order: its tracking number, as everywhere else. */
    public static function label(Order $order): string
    {
        return (string) (data_get($order, 'trackingNumber.tracking_number') ?? $order->public_id);
    }

    private static function billedByInvoice(): Builder
    {
        return Invoice::withoutEagerLoads()->whereNotNull('order_uuid')->whereNotIn('status', self::CLOSED);
    }

    private static function billedByLine(): Builder
    {
        return InvoiceItem::query()->whereNotNull('order_uuid')->whereHas('invoice', fn ($invoice) => $invoice->whereNotIn('status', self::CLOSED));
    }
}
