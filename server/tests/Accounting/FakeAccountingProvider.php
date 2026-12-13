<?php

namespace Fleetbase\Ledger\Tests\Accounting;

use Fleetbase\Ledger\Accounting\AbstractAccountingProvider;
use Fleetbase\Ledger\Accounting\AccountingSync;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\PushResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\Tenant;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Illuminate\Database\Eloquent\Model;

/**
 * An accounting system that lives in memory, for the sync core's tests. It records every call
 * (with the idempotency key that was in place), answers with whatever a test put in `$results`,
 * and throws whatever a test queued with `fail()`.
 */
class FakeAccountingProvider extends AbstractAccountingProvider
{
    public const KEY = 'fakebooks';

    /** @var array<string, bool> */
    public array $capabilities = [];

    public bool $configured = true;

    /** @var array<int, array<string, mixed>> */
    public array $fields = [
        ['key' => 'client_id', 'label' => 'Client ID'],
        ['key' => 'client_secret', 'label' => 'Client secret', 'secret' => true],
    ];

    /** @var array<int, array{method: string, key: ?string, job: ?string, arguments: array}> */
    public array $calls = [];

    /** @var array<string, array<int, \Throwable>> what each method throws next, in order */
    public array $failures = [];

    /** @var array<string, PushResult|\Closure> what each push method returns */
    public array $results = [];

    public ?AuthorizationResult $authorization = null;

    public ?TokenSet $refreshed = null;

    /** @var array<string, array> reference items by kind */
    public array $reference = [];

    /** @var array payments a pull reports */
    public array $payments = [];

    /** How failures that are not an AccountingSyncException are classified. */
    public ?\Closure $classifier = null;

    public int $sequence = 0;

    public function __construct()
    {
        $this->capabilities  = array_fill_keys(Capability::ALL, true);
        $this->authorization = new AuthorizationResult(
            new TokenSet('access-1', 'refresh-1', now()->addMinutes(30), null, ['accounting'], 'subject-1'),
            [new Tenant('org-1', 'Acme Books', 'GB', 'GBP')],
        );
        $this->refreshed = new TokenSet('access-2', 'refresh-2', now()->addMinutes(30));
    }

    /**
     * Make a method throw on its next call(s).
     */
    public function fail(string $method, \Throwable $e, int $times = 1): static
    {
        for ($i = 0; $i < $times; $i++) {
            $this->failures[$method][] = $e;
        }

        return $this;
    }

    /**
     * The calls made to one method.
     */
    public function callsTo(string $method): array
    {
        return array_values(array_filter($this->calls, fn (array $call) => $call['method'] === $method));
    }

    public function key(): string
    {
        return static::KEY;
    }

    public function label(): string
    {
        return 'Fakebooks';
    }

    public function capabilities(): array
    {
        return $this->capabilities;
    }

    public function credentialFields(): array
    {
        return $this->fields;
    }

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        $this->record(__FUNCTION__, func_get_args());

        return 'https://fakebooks.test/authorize?state=' . $state . '&redirect_uri=' . urlencode($redirectUri);
    }

    public function handleCallback(array $query, string $redirectUri): AuthorizationResult
    {
        $this->record(__FUNCTION__, func_get_args());

        return $this->authorization;
    }

    public function refresh(AccountingCredential $credential): TokenSet
    {
        $this->record(__FUNCTION__, func_get_args());

        return $this->refreshed;
    }

    public function disconnect(AccountingConnection $connection): void
    {
        $this->record(__FUNCTION__, func_get_args());
    }

    public function fetchReferenceData(AccountingConnection $connection, string $kind): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return $this->reference[$kind] ?? [];
    }

    public function pushContact(AccountingConnection $connection, Model $customer, ?AccountingLink $link = null): PushResult
    {
        return $this->push(__FUNCTION__, func_get_args(), 'Contact', $link);
    }

    public function pushInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $contact, ?AccountingLink $link = null): PushResult
    {
        return $this->push(__FUNCTION__, func_get_args(), 'Invoice', $link);
    }

    public function voidInvoice(AccountingConnection $connection, Invoice $invoice, AccountingLink $link): PushResult
    {
        return $this->push(__FUNCTION__, func_get_args(), 'Invoice', $link);
    }

    public function pushPayment(AccountingConnection $connection, Transaction $payment, Invoice $invoice, AccountingLink $invoiceLink): PushResult
    {
        return $this->push(__FUNCTION__, func_get_args(), 'Payment', null);
    }

    public function pullPayments(AccountingConnection $connection, ?\DateTimeInterface $since = null): array
    {
        $this->record(__FUNCTION__, func_get_args());

        return $this->payments;
    }

    public function classify(\Throwable $exception): SyncError
    {
        return $this->classifier ? ($this->classifier)($exception) : parent::classify($exception);
    }

    public function deepLink(AccountingConnection $connection, AccountingLink $link): ?string
    {
        return 'https://fakebooks.test/' . $connection->external_id . '/' . $link->external_id;
    }

    protected function push(string $method, array $arguments, string $type, ?AccountingLink $link): PushResult
    {
        $this->record($method, $arguments);

        $result = $this->results[$method] ?? null;
        if ($result instanceof \Closure) {
            $result = $result(...$arguments);
        }

        return $result ?? new PushResult(
            externalId: $link?->external_id ?? strtolower($type) . '-' . ++$this->sequence,
            externalType: $type,
            externalNumber: $type === 'Invoice' ? 'FB-' . $this->sequence : null,
            externalUrl: 'https://fakebooks.test/open/' . $this->sequence,
            externalUpdatedAt: now(),
            providerStatus: 200,
            correlationId: 'corr-' . count($this->calls),
        );
    }

    protected function record(string $method, array $arguments): void
    {
        $this->calls[] = ['method' => $method, 'key' => AccountingSync::idempotencyKey(), 'job' => AccountingSync::job()?->uuid, 'arguments' => $arguments];

        if (!empty($this->failures[$method])) {
            throw array_shift($this->failures[$method]);
        }
    }
}
