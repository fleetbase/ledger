<?php

namespace Fleetbase\Ledger\Accounting\Console\Commands;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily: refresh the tokens of connections that have been quiet, so a refresh token never lapses
 * just because nothing was synced for a while.
 *
 * Tokens are refreshed when the access token runs out within a day, when the provider said when
 * the refresh token runs out and that is within 14 days, or when they were last refreshed more
 * than 30 days ago.
 */
class RefreshTokens extends Command
{
    /** Refresh when the access token runs out within this many hours. */
    public const ACCESS_WITHIN_HOURS = 24;
    /** Refresh when the refresh token (where the provider gives its expiry) runs out within this many days. */
    public const REFRESH_WITHIN_DAYS = 14;
    /** Refresh tokens that have not been refreshed for this many days. */
    public const OLDER_THAN_DAYS = 30;

    /**
     * @var string
     */
    protected $signature = 'ledger:accounting:refresh-tokens';

    /**
     * @var string
     */
    protected $description = 'Refreshes accounting sync tokens that are about to expire or have not been used for a while';

    public function handle(AccountingProviderRegistry $providers, ConnectionManager $connections): int
    {
        $refreshed = 0;
        $live      = [AccountingConnection::STATUS_CONNECTED, AccountingConnection::STATUS_PAUSED, AccountingConnection::STATUS_PENDING];

        foreach (AccountingConnection::query()->whereIn('status', $live)->whereNotNull('credential_uuid')->with('credential')->get() as $connection) {
            if (!$connection->credential || !$providers->has($connection->provider) || !static::isDue($connection->credential)) {
                continue;
            }

            try {
                $connections->refreshCredential($connection);
                $refreshed++;
            } catch (\Throwable $e) {
                // A token the provider no longer accepts has already marked the connection as
                // needing a reconnect; anything else is tried again tomorrow.
                Log::channel('ledger')->warning('[Accounting sync] Tokens could not be refreshed.', ['connection' => $connection->public_id, 'error' => $e->getMessage()]);
                $this->warn(sprintf('Could not refresh the tokens of %s: %s', $connection->public_id, $e->getMessage()));
            }
        }

        $this->info(sprintf('Refreshed the tokens of %d connection(s).', $refreshed));

        return 0;
    }

    /**
     * Whether a credential's tokens should be refreshed today.
     */
    public static function isDue(AccountingCredential $credential): bool
    {
        if ($credential->expires_at !== null && $credential->expires_at->lte(now()->addHours(static::ACCESS_WITHIN_HOURS))) {
            return true;
        }

        if ($credential->refresh_expires_at !== null && $credential->refresh_expires_at->lte(now()->addDays(static::REFRESH_WITHIN_DAYS))) {
            return true;
        }

        return $credential->refreshed_at === null || $credential->refreshed_at->lte(now()->subDays(static::OLDER_THAN_DAYS));
    }
}
