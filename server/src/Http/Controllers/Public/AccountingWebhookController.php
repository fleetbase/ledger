<?php

namespace Fleetbase\Ledger\Http\Controllers\Public;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Contracts\ReceivesWebhooks;
use Fleetbase\Ledger\Accounting\Services\PaymentPuller;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

/**
 * Where an accounting system says that payments changed.
 *
 *   POST ledger/accounting/{provider}/webhook
 *
 * Public: the provider sends it with no session, and verifies it itself (`ReceivesWebhooks`).
 * A verified webhook queues a payment pull for every connection to each tenant it names; the
 * queue keeps one open pull per connection, so a burst of deliveries costs one pull. Paused
 * connections keep the pull until they resume, and ones that need reconnecting hold it.
 *
 * A failed verification is answered 400, as the gateway webhook does. Anything that goes wrong
 * after it is logged and answered 200, so the provider does not resend it forever; the daily
 * scheduled pull catches up whatever was missed.
 */
class AccountingWebhookController extends Controller
{
    /** The largest body read: far more than any provider sends. */
    public const MAX_BYTES = 1048576;

    /** A connection is pulled at most once in this many seconds by webhook, however often one arrives. */
    public const SETTLE_SECONDS = 60;

    /** Connections a pull is queued for. Paused ones keep it; ones that need reconnecting hold it. */
    protected const STATUSES = [AccountingConnection::STATUS_CONNECTED, AccountingConnection::STATUS_PAUSED, AccountingConnection::STATUS_NEEDS_RECONNECT];

    public function __construct(
        protected AccountingProviderRegistry $providers,
        protected SyncQueue $queue,
        protected PaymentPuller $puller,
    ) {
    }

    public function handle(Request $request, string $provider): JsonResponse
    {
        $handler = $this->providers->has($provider) ? $this->providers->get($provider) : null;
        // Without its secret the provider cannot verify anything: there is no webhook to answer.
        if (!$handler instanceof ReceivesWebhooks || !$handler->webhookReady()) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ((int) $request->headers->get('Content-Length', '0') > static::MAX_BYTES || strlen((string) $request->getContent()) > static::MAX_BYTES) {
            return response()->json(['message' => 'Too large.'], 413);
        }

        try {
            $verified = $handler->verifyWebhook($request);
        } catch (\Throwable) {
            $verified = false;
        }

        if (!$verified) {
            Log::channel('ledger')->warning('[Accounting sync] A webhook failed verification.', ['provider' => $provider, 'ip' => $request->ip()]);

            return response()->json(['message' => 'Signature verification failed.'], 400);
        }

        try {
            $tenants = array_values(array_unique(array_filter(array_map(fn ($tenant) => is_scalar($tenant) ? trim((string) $tenant) : '', $handler->webhookTenants($request)), fn (string $tenant) => $tenant !== '')));

            if ($tenants !== []) {
                $connections = AccountingConnection::query()->where('provider', $provider)->whereIn('external_id', $tenants)->whereIn('status', static::STATUSES)->get();
                foreach ($connections as $connection) {
                    if ($this->puller->wanted($connection)) {
                        $notBefore = $this->notBefore($connection);
                        $notBefore === null
                            ? $this->queue->enqueue($connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_WEBHOOK)
                            : $this->queue->enqueueNotBefore($notBefore, $connection, AccountingSyncJob::ACTION_PULL_PAYMENTS, null, null, AccountingSyncJob::TRIGGER_WEBHOOK);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::channel('ledger')->error('[Accounting sync] A verified webhook could not be read.', ['provider' => $provider, 'error' => $e->getMessage()]);
        }

        return response()->json(['message' => 'Received.']);
    }

    /**
     * A connection pulled less than a minute ago is pulled again once the minute is up (the
     * sweep starts it), so a burst or a replay of deliveries costs one pull a minute.
     */
    protected function notBefore(AccountingConnection $connection): ?\DateTimeInterface
    {
        $next = $connection->last_pulled_at?->copy()->addSeconds(static::SETTLE_SECONDS);

        return $next !== null && $next->isFuture() ? $next : null;
    }
}
