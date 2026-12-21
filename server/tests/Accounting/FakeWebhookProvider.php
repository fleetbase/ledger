<?php

namespace Fleetbase\Ledger\Tests\Accounting;

use Fleetbase\Ledger\Accounting\Contracts\ReceivesWebhooks;
use Illuminate\Http\Request;

/**
 * A fake provider that tells Ledger, by webhook, which of its tenants have new payments. A
 * request is genuine when its `X-Fake-Signature` header is `valid`.
 */
class FakeWebhookProvider extends FakeAccountingProvider implements ReceivesWebhooks
{
    public bool $ready = true;

    /** @var array<int, mixed> */
    public array $tenants = ['org-1'];

    public ?\Throwable $verifyFails = null;

    public ?\Throwable $tenantsFail = null;

    public function webhookReady(): bool
    {
        return $this->ready;
    }

    public function verifyWebhook(Request $request): bool
    {
        $this->calls[] = ['method' => 'verifyWebhook', 'key' => null, 'job' => null, 'arguments' => [$request->getContent()]];
        if ($this->verifyFails) {
            throw $this->verifyFails;
        }

        return $request->header('X-Fake-Signature') === 'valid';
    }

    public function webhookTenants(Request $request): array
    {
        $this->calls[] = ['method' => 'webhookTenants', 'key' => null, 'job' => null, 'arguments' => [$request->getContent()]];
        if ($this->tenantsFail) {
            throw $this->tenantsFail;
        }

        return $this->tenants;
    }
}
