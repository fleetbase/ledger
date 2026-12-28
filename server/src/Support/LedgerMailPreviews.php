<?php

namespace Fleetbase\Ledger\Support;

use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Ledger\Notifications\CustomerStatement;
use Fleetbase\Ledger\Notifications\DriverCashLimitReached;
use Fleetbase\Ledger\Notifications\InvoiceSent;
use Fleetbase\Ledger\Notifications\PaymentReceipt;
use Fleetbase\Ledger\Notifications\RefundUriAvailable;
use Fleetbase\Support\MailPreviews;
use Fleetbase\Support\MailSamples;

/**
 * Ledger's emails, for core's MailPreviews (System admin › Messaging › Previews).
 */
class LedgerMailPreviews
{
    public static function register(): void
    {
        // Core releases before the previews do not have the registry
        class_exists(MailPreviews::class) && static::registerSamples();
    }

    protected static function registerSamples(): void
    {
        MailPreviews::register('Ledger', [
            [
                'class'  => InvoiceSent::class,
                'name'   => 'Invoice',
                'group'  => 'Invoices',
                'sent'   => 'When an invoice is sent to its customer',
                'to'     => 'The customer',
                'sample' => fn () => new InvoiceSent(static::invoice()),
            ],
            [
                'class'  => InvoiceSent::class,
                'name'   => 'Invoice reminder',
                'group'  => 'Invoices',
                'sent'   => 'When a reminder is sent for an unpaid invoice',
                'to'     => 'The customer',
                'sample' => fn () => new InvoiceSent(static::invoice(), ['is_reminder' => true]),
            ],
            [
                'class'  => CustomerStatement::class,
                'name'   => 'Statement',
                'group'  => 'Invoices',
                'sent'   => 'When a customer is sent a statement of their open invoices',
                'to'     => 'The customer',
                'sample' => fn () => new CustomerStatement(collect([static::invoice()])),
            ],
            [
                'class'  => PaymentReceipt::class,
                'name'   => 'Payment receipt',
                'group'  => 'Payments',
                'sent'   => 'When a payment for an invoice arrives',
                'to'     => 'The customer',
                'sample' => fn () => new PaymentReceipt(static::invoice(['amount_paid' => 128000, 'balance' => 0]), 128000, ['method' => 'card', 'paid_at' => now()]),
            ],
            [
                'class'  => RefundUriAvailable::class,
                'name'   => 'Refund ready to collect',
                'group'  => 'Payments',
                'sent'   => 'When a refund the customer has to collect is issued',
                'to'     => 'The customer',
                'sample' => fn () => new RefundUriAvailable(static::invoice(), MailSamples::model(GatewayTransaction::class, ['uuid' => MailSamples::COMPANY_UUID, 'public_id' => 'gtxn_sample', 'amount' => 24000, 'currency' => 'USD', 'created_at' => now()]), 'taler://refund/sample'),
            ],
            [
                'class'  => AccountingSyncNeedsAttention::class,
                'name'   => 'Accounting needs reconnecting',
                'group'  => 'Accounting',
                'sent'   => 'When the connection to an accounting service stops working',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => static::accounting(AccountingSyncNeedsAttention::REASON_RECONNECT),
            ],
            [
                'class'  => AccountingSyncNeedsAttention::class,
                'name'   => 'Accounting records failing',
                'group'  => 'Accounting',
                'sent'   => 'When records cannot be sent to an accounting service',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => static::accounting(AccountingSyncNeedsAttention::REASON_FAILING),
            ],
            [
                'class'  => DriverCashLimitReached::class,
                'name'   => 'Driver holds too much cash',
                'group'  => 'Cash on delivery',
                'sent'   => 'When a driver holds more collected cash than their limit',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new DriverCashLimitReached((object) ['name' => 'Jordan Reyes', 'public_id' => 'driver_sample', 'uuid' => null], ['currency' => 'USD', 'holding' => 62000, 'limit' => 50000, 'stop_cod_offers' => true]),
            ],
        ]);
    }

    protected static function invoice(array $attributes = []): Invoice
    {
        return MailSamples::model(Invoice::class, array_merge([
            'uuid'         => MailSamples::COMPANY_UUID,
            'public_id'    => 'invoice_sample',
            // The emails look the sender up by uuid
            'company_uuid' => MailSamples::storedCompany()->uuid,
            'number'       => 'INV-1042',
            'currency'     => 'USD',
            'date'         => now()->subDays(10),
            'due_date'     => now()->addDays(4),
            'subtotal'     => 120000,
            'tax'          => 8000,
            'total_amount' => 128000,
            'amount_paid'  => 0,
            'balance'      => 128000,
        ], $attributes), [
            'customer' => MailSamples::user(['name' => 'Harbour Foods', 'email' => 'accounts@harbourfoods.example']),
            'order'    => null,
            'template' => null,
            'items'    => collect([
                MailSamples::model(InvoiceItem::class, ['description' => 'Delivery, Singapore to Johor Bahru', 'quantity' => 4, 'unit_price' => 25000, 'amount' => 100000]),
                MailSamples::model(InvoiceItem::class, ['description' => 'Waiting time', 'quantity' => 2, 'unit_price' => 10000, 'amount' => 20000]),
            ]),
        ]);
    }

    protected static function accounting(string $reason): AccountingSyncNeedsAttention
    {
        return new AccountingSyncNeedsAttention(MailSamples::model(AccountingConnection::class, ['provider' => 'xero', 'external_name' => 'Northline Freight']), ['provider' => 'Xero', 'reason' => $reason]);
    }
}
