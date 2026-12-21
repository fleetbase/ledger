<?php

namespace Fleetbase\Ledger\Accounting\Contracts;

use Illuminate\Http\Request;

/**
 * A provider that tells Ledger by webhook when payments change in the accounting system, so its
 * payments are pulled when something happened there rather than every 15 minutes.
 *
 * The webhook arrives at `POST /ledger/accounting/{provider}/webhook`, with no session. Ledger
 * asks the provider to verify it before anything in it is read, then queues a payment pull for
 * every connection to each tenant it names. The webhook only says where to look: what is
 * recorded always comes from `pullPayments()`, so a repeated or late delivery costs one more
 * pull and changes nothing.
 *
 * While `webhookReady()` is true, the scheduled pull still runs for a connection that nothing
 * has pulled for a day, in case a delivery was lost. While it is false (the provider's webhook
 * secret is not set up on this instance), the provider is polled like any other.
 */
interface ReceivesWebhooks
{
    /** Whether webhooks can be verified on this instance, so they can stand in for the 15-minute poll. */
    public function webhookReady(): bool;

    /** Whether the request really comes from the provider. Nothing in it is trusted before this. */
    public function verifyWebhook(Request $request): bool;

    /**
     * The tenants (each connection's `external_id`) whose payments changed, as the verified
     * request names them.
     *
     * @return array<int, string>
     */
    public function webhookTenants(Request $request): array;
}
