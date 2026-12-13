<?php

namespace Fleetbase\Ledger\Accounting;

/**
 * The lists Ledger caches from an accounting system for its mapping screens.
 */
final class ReferenceKind
{
    public const ACCOUNT      = 'account';
    public const TAX_RATE     = 'tax_rate';
    public const CURRENCY     = 'currency';
    public const ORGANISATION = 'organisation';

    public const ALL = [self::ACCOUNT, self::TAX_RATE, self::CURRENCY, self::ORGANISATION];
}
