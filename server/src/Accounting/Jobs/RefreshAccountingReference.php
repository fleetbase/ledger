<?php

namespace Fleetbase\Ledger\Accounting\Jobs;

use Fleetbase\Ledger\Accounting\Services\ReferenceService;
use Fleetbase\Ledger\Models\AccountingConnection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Fetch a connection's lists (accounts, tax rates, currencies, organisation) in the background,
 * right after it connects, so the mapping screen has them when the user gets there.
 */
class RefreshAccountingReference implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $connectionUuid)
    {
    }

    public function handle(ReferenceService $reference): void
    {
        $connection = AccountingConnection::query()->where('uuid', $this->connectionUuid)->first();
        if (!$connection || !$connection->isConnected()) {
            return;
        }

        try {
            $reference->refresh($connection);
        } catch (\Throwable $e) {
            // The daily refresh and the mapping screen's Refresh button will try again.
            Log::channel('ledger')->warning('[Accounting sync] The provider lists could not be fetched after connecting.', ['connection' => $connection->public_id, 'error' => $e->getMessage()]);
        }
    }
}
