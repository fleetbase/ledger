<?php

namespace Fleetbase\Ledger\Accounting;

/**
 * What an accounting provider can do. Ledger asks before it queues work a provider cannot take.
 */
final class Capability
{
    public const PUSH_CONTACTS   = 'push_contacts';
    public const PUSH_INVOICES   = 'push_invoices';
    public const UPDATE_INVOICES = 'update_invoices';
    public const VOID_INVOICES   = 'void_invoices';
    public const PUSH_PAYMENTS   = 'push_payments';
    public const PULL_PAYMENTS   = 'pull_payments';
    /** An authorisation can cover several organisations, and the user picks one. */
    public const MULTIPLE_TENANTS = 'multiple_tenants';
    /** Its app credentials can be entered on the instance admin screen. */
    public const ADMIN_CREDENTIALS = 'admin_credentials';

    public const ALL = [
        self::PUSH_CONTACTS, self::PUSH_INVOICES, self::UPDATE_INVOICES, self::VOID_INVOICES,
        self::PUSH_PAYMENTS, self::PULL_PAYMENTS, self::MULTIPLE_TENANTS, self::ADMIN_CREDENTIALS,
    ];
}
