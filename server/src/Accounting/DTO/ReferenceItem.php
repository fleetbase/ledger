<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * One row of a provider's list: an account, a tax rate, a currency, or the organisation itself.
 */
final class ReferenceItem
{
    /**
     * @param string               $externalId the provider's id (what a mapping stores)
     * @param string|null          $code       the code people recognise (account code, tax type)
     * @param string|null          $type       the provider's type (REVENUE, BANK, ...), for filtering dropdowns
     * @param array<string, mixed> $attributes anything else (a tax rate's percentage as `rate`, an account's `currency`)
     */
    public function __construct(
        public string $externalId,
        public ?string $name = null,
        public ?string $code = null,
        public ?string $type = null,
        public bool $active = true,
        public array $attributes = [],
    ) {
    }
}
