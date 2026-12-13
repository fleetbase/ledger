<?php

namespace Fleetbase\Ledger\Accounting;

use Fleetbase\Ledger\Accounting\DTO\SyncError;

/**
 * Thrown by Ledger or a provider when it already knows what kind of failure it has: the queue
 * uses the error it carries instead of asking the provider to classify the exception.
 */
class AccountingSyncException extends \RuntimeException
{
    public function __construct(public SyncError $error, ?\Throwable $previous = null)
    {
        parent::__construct($error->message, 0, $previous);
    }

    public static function fixMapping(string $message, ?string $code = null): self
    {
        return new self(SyncError::fixMapping($message, $code));
    }

    public static function fixRecord(string $message, ?string $code = null): self
    {
        return new self(SyncError::fixRecord($message, $code));
    }

    public static function giveUp(string $message, ?string $code = null): self
    {
        return new self(new SyncError(SyncError::GIVE_UP, $message, $code));
    }

    public static function reauthorise(string $message, ?string $code = null): self
    {
        return new self(new SyncError(SyncError::REAUTHORISE, $message, $code));
    }
}
