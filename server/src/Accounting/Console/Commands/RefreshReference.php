<?php

namespace Fleetbase\Ledger\Accounting\Console\Commands;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Services\ReferenceService;
use Fleetbase\Ledger\Models\AccountingConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily: fetch each connected accounting system's accounts, tax rates, currencies and
 * organisation again, so the mapping screen notices an account that was archived or added.
 */
class RefreshReference extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ledger:accounting:refresh-reference';

    /**
     * @var string
     */
    protected $description = 'Refreshes the cached lists (accounts, tax rates, ...) of each connected accounting system';

    public function handle(AccountingProviderRegistry $providers, ReferenceService $reference): int
    {
        $refreshed = 0;
        foreach (AccountingConnection::query()->where('status', AccountingConnection::STATUS_CONNECTED)->get() as $connection) {
            if (!$providers->has($connection->provider)) {
                continue;
            }

            try {
                $reference->refresh($connection);
                $refreshed++;
            } catch (\Throwable $e) {
                // One connection's trouble must not stop the others; tomorrow tries again.
                Log::channel('ledger')->warning('[Accounting sync] The provider lists could not be refreshed.', ['connection' => $connection->public_id, 'error' => $e->getMessage()]);
                $this->warn(sprintf('Could not refresh %s: %s', $connection->public_id, $e->getMessage()));
            }
        }

        $this->info(sprintf('Refreshed the lists of %d connection(s).', $refreshed));

        return 0;
    }
}
