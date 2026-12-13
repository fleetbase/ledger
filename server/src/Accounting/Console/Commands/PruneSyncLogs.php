<?php

namespace Fleetbase\Ledger\Accounting\Console\Commands;

use Fleetbase\Ledger\Accounting\Services\OAuthStateService;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Illuminate\Console\Command;

/**
 * Daily: delete what the accounting sync log no longer needs: log lines and finished jobs older
 * than 90 days, and connection requests (OAuth states) that expired or were used.
 */
class PruneSyncLogs extends Command
{
    public const KEEP_DAYS = 90;

    /** States a job stays in for good. */
    protected const FINISHED_STATES = [
        AccountingSyncJob::STATE_SUCCEEDED, AccountingSyncJob::STATE_SKIPPED, AccountingSyncJob::STATE_FAILED, AccountingSyncJob::STATE_CANCELLED,
    ];

    /**
     * @var string
     */
    protected $signature = 'ledger:accounting:prune-logs';

    /**
     * @var string
     */
    protected $description = 'Deletes accounting sync log lines and finished jobs older than 90 days, and expired connection requests';

    public function handle(OAuthStateService $states): int
    {
        $before = now()->subDays(static::KEEP_DAYS);

        // Deleted for good: these tables only ever grow, and nothing reads a soft-deleted line.
        $logs   = AccountingSyncLog::query()->where('created_at', '<', $before)->forceDelete();
        $jobs   = AccountingSyncJob::query()->whereIn('state', static::FINISHED_STATES)->where('updated_at', '<', $before)->forceDelete();
        $states = $states->prune();

        $this->info(sprintf('Deleted %d log line(s), %d finished job(s) and %d connection request(s).', $logs, $jobs, $states));

        return 0;
    }
}
