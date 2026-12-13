<?php

namespace Fleetbase\Ledger\Accounting\DTO;

/**
 * A failure, classified: the class decides what the queue does next.
 */
final class SyncError
{
    /** Network trouble, a 5xx: try again later with backoff. */
    public const RETRY = 'retry';
    /** Rate or daily limit: try again at `retryAt`; not counted as an attempt. */
    public const WAIT = 'wait';
    /** Token revoked or expired, organisation gone: the connection needs reconnecting. */
    public const REAUTHORISE = 'reauthorise';
    /** A mapping is missing or points at something archived: blocked until the mapping is saved. */
    public const FIX_MAPPING = 'fix_mapping';
    /** The provider rejected the record itself: failed until the record changes or someone retries. */
    public const FIX_RECORD = 'fix_record';
    /** Nothing will make this work (already paid there, not supported): stop, do not retry. */
    public const GIVE_UP = 'give_up';

    public const CLASSES = [self::RETRY, self::WAIT, self::REAUTHORISE, self::FIX_MAPPING, self::FIX_RECORD, self::GIVE_UP];

    /*
     * Codes the queue itself understands, whatever the class. A provider that finds one of these
     * while updating a record passes the code, and Ledger marks the record's link to match.
     */
    /** The record was edited there since Ledger last wrote it: nothing is overwritten until a person chooses. */
    public const CODE_CHANGED_THERE = 'changed_there';
    /** The record no longer exists there: the link is marked "deleted there" and can be recreated. */
    public const CODE_DELETED_THERE = 'deleted_there';
    /** The record can no longer be changed there (it has a payment, or sits in a locked period): "out of sync". */
    public const CODE_LOCKED_THERE = 'locked_there';

    /**
     * @param string                  $class          one of the constants above
     * @param string                  $message        in plain words, for the person reading the log
     * @param string|null             $code           a short stable code ('duplicate_number', 'period_locked')
     * @param \DateTimeInterface|null $retryAt        for WAIT: when the provider will take requests again
     * @param int|null                $providerStatus HTTP status
     * @param string|null             $providerBody   the provider's response, trimmed by Ledger before it is stored
     */
    public function __construct(
        public string $class,
        public string $message,
        public ?string $code = null,
        public ?\DateTimeInterface $retryAt = null,
        public ?int $providerStatus = null,
        public ?string $providerBody = null,
        public ?string $correlationId = null,
    ) {
    }

    public static function retry(string $message, ?string $code = null): self
    {
        return new self(self::RETRY, $message, $code);
    }

    public static function fixRecord(string $message, ?string $code = null): self
    {
        return new self(self::FIX_RECORD, $message, $code);
    }

    public static function fixMapping(string $message, ?string $code = null): self
    {
        return new self(self::FIX_MAPPING, $message, $code);
    }
}
