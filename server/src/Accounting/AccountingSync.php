<?php

namespace Fleetbase\Ledger\Accounting;

use Fleetbase\Ledger\Models\AccountingSyncJob;

/**
 * What a provider can ask about the push it is in the middle of.
 *
 * The queue sets this around every call to `pushContact`, `pushInvoice`, `voidInvoice` and
 * `pushPayment`, so a provider reads the idempotency key here instead of taking it as an argument.
 */
final class AccountingSync
{
    public const KEY_LENGTH = 40;

    private static ?string $idempotencyKey = null;

    private static ?AccountingSyncJob $job = null;

    /**
     * The key to hand to the provider's own idempotency mechanism: the same for every retry of
     * the same job with the same payload, different once the record changes. Null outside a push.
     */
    public static function idempotencyKey(): ?string
    {
        return self::$idempotencyKey;
    }

    /**
     * The queue row being worked on, or null outside a push.
     */
    public static function job(): ?AccountingSyncJob
    {
        return self::$job;
    }

    /**
     * The key for a job and the payload it is about to send: 40 characters of `[a-f0-9]`, short
     * and plain enough for every provider's limit. A job that sends two things (a contact, then
     * its invoice) passes a different payload for each, so they never share a key.
     */
    public static function keyFor(AccountingSyncJob $job, string $payload): string
    {
        return substr(hash('sha256', $job->uuid . ':' . $payload), 0, self::KEY_LENGTH);
    }

    /**
     * Run one provider call with its job and key in place, and put back whatever was there.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public static function during(AccountingSyncJob $job, string $idempotencyKey, callable $callback): mixed
    {
        [$previousJob, $previousKey] = [self::$job, self::$idempotencyKey];
        self::$job                   = $job;
        self::$idempotencyKey        = $idempotencyKey;

        try {
            return $callback();
        } finally {
            self::$job            = $previousJob;
            self::$idempotencyKey = $previousKey;
        }
    }
}
