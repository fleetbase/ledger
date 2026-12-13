<?php

namespace Fleetbase\Ledger\Accounting;

/**
 * What a user maps to the accounting system.
 */
final class MappingKind
{
    /** The account invoice lines are posted to. One row, local key ''. */
    public const SALES_ACCOUNT = 'sales_account';
    /** The account a payment lands in, by Ledger payment method; local key '' is the default. */
    public const PAYMENT_ACCOUNT = 'payment_account';
    /** The tax rate for a tax percentage; the local key is the percentage ('0', '7.5', '20'). */
    public const TAX_RATE = 'tax_rate';

    public const ALL = [self::SALES_ACCOUNT, self::PAYMENT_ACCOUNT, self::TAX_RATE];
}
