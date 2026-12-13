<?php

namespace Fleetbase\Ledger\Accounting\Jobs;

use Fleetbase\Ledger\Accounting\Services\SyncProcessor;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A nudge to work on one row of the accounting sync queue.
 *
 * The row is the queue; this only carries its uuid. It goes on the default queue (no queue name,
 * because the stock worker consumes nothing else), and it is never retried by Laravel: the row
 * keeps its own attempts and the sweep dispatches it again when it is due.
 */
class ProcessAccountingSyncJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $syncJobUuid)
    {
    }

    public function handle(SyncProcessor $processor): void
    {
        $job = AccountingSyncJob::query()->where('uuid', $this->syncJobUuid)->first();
        if ($job) {
            $processor->process($job);
        }
    }
}
