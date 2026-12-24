<?php

namespace Fleetbase\Ledger\Accounting\Console\Commands;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Contracts\ReceivesWebhooks;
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
 *
 * A provider whose webhook is set up (it implements ReceivesWebhooks and says it is ready) is
 * told about payments as they happen, so its connections are only swept once a day, to catch a
 * delivery that never arrived.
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

    /** Hours between safety-net pulls for a connection whose provider sends webhooks. */
    public const WEBHOOK_SWEEP_HOURS = 24;

    public function handle(SyncQueue $queue, PaymentPuller $puller, AccountingProviderRegistry $registry): int
    {
        $queued = 0;
        foreach (AccountingConnection::query()->where('status', AccountingConnection::STATUS_CONNECTED)->get() as $connection) {
            if ($puller->wanted($connection) && !$this->coveredByWebhook($connection, $registry)) {
                $queue->enqueue($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_SCHEDULE);
                $queued++;
            }
        }

        $this->info(sprintf('Queued a payment pull for %d connection(s).', $queued));

        return 0;
    }

    /**
     * Whether webhooks keep this connection up to date, so the 15-minute poll can skip it until
     * the daily sweep is due.
     */
    private function coveredByWebhook(AccountingConnection $connection, AccountingProviderRegistry $registry): bool
    {
        $provider = $registry->has($connection->provider) ? $registry->get($connection->provider) : null;
        if (!$provider instanceof ReceivesWebhooks || !$provider->webhookReady()) {
            return false;
        }

        return $connection->last_pulled_at !== null
            && $connection->last_pulled_at->gt(now()->subHours(self::WEBHOOK_SWEEP_HOURS));
    }
}
