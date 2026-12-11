<?php

namespace Fleetbase\Ledger\Accounting\Console\Commands;

use Fleetbase\Ledger\Accounting\Services\PaymentPuller;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Illuminate\Console\Command;

/**
 * Every 15 minutes: queue a pull of the payments recorded in each connected accounting system.
 *
 * The pull goes through the sync queue like everything else, so it takes its turn on the
 * connection and a provider that says "wait" or "reconnect" is handled the same way. A
 * connection whose provider cannot report payments, or whose user turned pulling off, is passed
 * over without a word.
 */
class PullPayments extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ledger:accounting:pull-payments';

    /**
     * @var string
     */
    protected $description = 'Queues a pull of payments recorded in each connected accounting system';

    public function handle(SyncQueue $queue, PaymentPuller $puller): int
    {
        $queued = 0;
        foreach (AccountingConnection::query()->where('status', AccountingConnection::STATUS_CONNECTED)->get() as $connection) {
            if ($puller->wanted($connection)) {
                $queue->enqueue($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_SCHEDULE);
                $queued++;
            }
        }

        $this->info(sprintf('Queued a payment pull for %d connection(s).', $queued));

        return 0;
    }
}
