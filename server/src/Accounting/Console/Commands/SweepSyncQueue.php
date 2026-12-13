<?php

namespace Fleetbase\Ledger\Accounting\Console\Commands;

use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Illuminate\Console\Command;

/**
 * Every minute: dispatch the rows of the accounting sync queue that are due. The table is the
 * source of truth, so this is what makes a lost queue message or a restarted worker harmless.
 */
class SweepSyncQueue extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ledger:accounting:sweep';

    /**
     * @var string
     */
    protected $description = 'Dispatches the accounting sync jobs that are due';

    public function handle(SyncQueue $queue): int
    {
        $this->info(sprintf('Dispatched %d accounting sync job(s).', $queue->sweep()));

        return 0;
    }
}
