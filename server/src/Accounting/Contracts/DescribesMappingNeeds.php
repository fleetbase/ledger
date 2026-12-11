<?php

namespace Fleetbase\Ledger\Accounting\Contracts;

use Fleetbase\Ledger\Models\AccountingConnection;

/**
 * Optional, for a provider that does not need every kind of mapping on every connection (one
 * whose organisation works tax out by itself needs no tax rates mapped, for example).
 *
 * A provider that does not implement this needs all three kinds, as before.
 */
interface DescribesMappingNeeds
{
    /**
     * Which kinds of mapping this connection needs: any of
     * `['sales_account' => bool, 'payment_accounts' => bool, 'tax_rates' => bool]`. A missing key
     * means true. For a kind that is false, the mapping screen asks for nothing and
     * `AccountingMappings` returns null instead of throwing.
     *
     * @return array{sales_account?: bool, payment_accounts?: bool, tax_rates?: bool}
     */
    public function mappingNeeds(AccountingConnection $connection): array;
}
