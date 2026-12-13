<?php

namespace Fleetbase\Ledger\Tests\Accounting;

use Fleetbase\Ledger\Accounting\Contracts\DescribesMappingNeeds;
use Fleetbase\Ledger\Models\AccountingConnection;

/**
 * A fake provider that says which kinds of mapping a connection needs.
 */
class FakeMappingNeedsProvider extends FakeAccountingProvider implements DescribesMappingNeeds
{
    /** @var array<string, bool> */
    public array $needs = [];

    public function mappingNeeds(AccountingConnection $connection): array
    {
        return $this->needs;
    }
}
