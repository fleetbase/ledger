<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * A payment recorded in the accounting system, as the provider reports it.
 */
final class PulledPayment
{
    /**
     * @param string               $externalId        the payment's id there
     * @param string               $invoiceExternalId the id of the invoice it pays, as stored on the invoice's link
     * @param int                  $amount            in the currency's smallest unit
     * @param string               $status            'active', or 'deleted' when it was removed there
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public string $externalId,
        public string $invoiceExternalId,
        public int $amount,
        public ?string $currency = null,
        public ?\DateTimeInterface $paidAt = null,
        public ?string $reference = null,
        public string $status = 'active',
        public ?\DateTimeInterface $updatedAt = null,
        public array $attributes = [],
    ) {
    }
}
