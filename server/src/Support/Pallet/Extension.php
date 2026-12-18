<?php

namespace Fleetbase\Ledger\Support\Pallet;

use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Models\Setting;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Support\Extensions;
use Illuminate\Support\Facades\Schema;

/**
 * Plugs Ledger into Pallet's server. Pallet has nothing of Ledger in it: a sales order is invoiced
 * when it ships, a return that is credited gets a credit note, and the order's document carries what
 * Ledger knows of it, all added here and only when Pallet is installed.
 */
class Extension
{
    /** What an invoice's `subject_type` says for a Pallet sales order. */
    public const SUBJECT = 'pallet:sales-order';

    /** Channels of Pallet's own. An order another extension brought was sold, and paid for, there. */
    public const OWN_CHANNELS = ['manual', 'api'];

    protected static ?bool $ready = null;

    public static function installed(): bool
    {
        return class_exists(Extensions::class);
    }

    /** Whether Ledger's tables for this are there: until its migration has run, nothing is written or shown. */
    public static function ready(): bool
    {
        if (static::$ready === null) {
            try {
                static::$ready = CreditNote::ready() && Schema::connection((new CreditNote())->getConnectionName())->hasColumn('ledger_invoices', 'subject_uuid');
            } catch (\Throwable) {
                return false;
            }
        }

        return static::$ready;
    }

    public static function flush(): void
    {
        static::$ready = null;
        CreditNote::forgetReady();
    }

    /** Whether an order that ships is invoiced without anybody asking (Ledger's invoice settings). */
    public static function isAutomatic(?string $companyUuid = null): bool
    {
        $settings = Setting::lookupForCompany($companyUuid ?? session('company'), 'ledger.invoice-settings', []);

        return (bool) data_get(is_array($settings) ? $settings : [], 'pallet_auto_invoice', true);
    }

    public static function register(): void
    {
        if (!static::installed()) {
            return;
        }

        Extensions::add(Extensions::SHIPMENT_EVENTS, 'ledger', fn (Shipment $shipment, string $event) => static::ready() ? OrderInvoices::shipment($shipment, $event) : null);
        Extensions::add(Extensions::RETURN_CREDITS, 'ledger', fn (SalesReturn $return, bool $isPreview = true) => static::ready() ? ReturnCredits::credits($return, $isPreview) : []);
        Extensions::add(Extensions::SALES_ROWS, 'ledger', fn (SalesOrder $order) => static::ready() ? OrderView::row($order) : null);
        Extensions::add(Extensions::SALES_DOCUMENT, 'ledger', fn (SalesOrder $order) => static::ready() ? OrderView::document($order) : null);
        Extensions::add(Extensions::SALES_TIMELINE, 'ledger', fn (SalesOrder $order) => static::ready() ? OrderView::timeline($order) : []);
        Extensions::add(Extensions::SALES_EXPORT, 'ledger_invoices', ['label' => 'Invoices', 'value' => fn (SalesOrder $order) => static::ready() ? OrderInvoices::of($order)->pluck('number')->implode(', ') : null]);
    }
}
