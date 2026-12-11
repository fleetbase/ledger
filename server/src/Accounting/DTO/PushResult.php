<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * What happened when a record was sent. Ledger writes it to the record's link.
 */
final class PushResult
{
    public const SYNCED  = 'synced';
    public const SKIPPED = 'skipped';
    public const VOIDED  = 'voided';
    /** Sent, but something needs a person: totals differ, several contacts match. */
    public const NEEDS_ATTENTION = 'needs_attention';

    /**
     * @param string|null             $externalId        the record's id there (null only when skipped)
     * @param string|null             $externalType      what the provider calls it ('Invoice')
     * @param \DateTimeInterface|null $externalUpdatedAt the provider's updated time after this write
     * @param string                  $state             one of the constants above
     * @param string|null             $message           shown in the log when skipped or needing attention
     * @param array<string, mixed>    $attributes        kept on the link for later updates (line ids, sync tokens)
     * @param int|null                $providerStatus    HTTP status, for the log
     * @param string|null             $correlationId     the provider's request id, for the log
     */
    public function __construct(
        public ?string $externalId = null,
        public ?string $externalType = null,
        public ?string $externalNumber = null,
        public ?string $externalUrl = null,
        public ?\DateTimeInterface $externalUpdatedAt = null,
        public string $state = self::SYNCED,
        public ?string $message = null,
        public array $attributes = [],
        public ?int $providerStatus = null,
        public ?string $correlationId = null,
    ) {
    }

    public static function skipped(string $message): self
    {
        return new self(state: self::SKIPPED, message: $message);
    }
}
