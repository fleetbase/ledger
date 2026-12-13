<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Models\AccountingSyncJob;

/**
 * How one attempt at a queue row ended when nothing was thrown: what state the row goes to and
 * the sentence the sync log shows for it.
 */
final class SyncOutcome
{
    /**
     * @param string                  $state   the row's next state: succeeded, skipped, or queued (come back later)
     * @param string                  $summary for the log, in plain words
     * @param PushResult|null         $result  what the provider returned, when it was called
     * @param \DateTimeInterface|null $retryAt for queued: when to look again
     * @param bool                    $quiet   nothing a person needs to read: no log line
     */
    public function __construct(
        public string $state,
        public string $summary,
        public ?PushResult $result = null,
        public ?\DateTimeInterface $retryAt = null,
        public bool $quiet = false,
    ) {
    }

    public static function succeeded(string $summary, ?PushResult $result = null, bool $quiet = false): self
    {
        return new self(AccountingSyncJob::STATE_SUCCEEDED, $summary, $result, null, $quiet);
    }

    public static function skipped(string $summary, ?PushResult $result = null): self
    {
        return new self(AccountingSyncJob::STATE_SKIPPED, $summary, $result);
    }

    /**
     * Not yet: something else has to happen first. Not an attempt, and not worth a log line.
     */
    public static function later(string $summary, \DateTimeInterface $retryAt): self
    {
        return new self(AccountingSyncJob::STATE_QUEUED, $summary, null, $retryAt, true);
    }

    /**
     * From what a provider returned: a result it marked skipped skips the row, with its reason.
     */
    public static function fromResult(PushResult $result, string $summary): self
    {
        if ($result->state === PushResult::SKIPPED) {
            return self::skipped($result->message ?: $summary, $result);
        }

        return self::succeeded($result->state === PushResult::NEEDS_ATTENTION && $result->message ? $summary . ' ' . $result->message : $summary, $result);
    }
}
