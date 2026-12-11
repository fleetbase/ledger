<?php

namespace Fleetbase\Ledger\Accounting;

use Fleetbase\Ledger\Accounting\Contracts\DescribesMappingNeeds;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Fleetbase\Ledger\Support\PaymentMethods;
use Illuminate\Support\Collection;

/**
 * A connection's mappings, as a provider reads them while it builds a payload:
 *
 *     $mappings = AccountingMappings::for($connection);
 *     $mappings->salesAccount()->external_code;
 *     $mappings->paymentAccount($payment->payment_method)->external_id;
 *     $mappings->taxRate($item->tax_rate)->external_id;
 *
 * Each returns the mapping, or throws `AccountingSyncException::fixMapping()` with what the user
 * has to do ("Choose a sales account"): the queue blocks the job until mappings are saved. A
 * provider that says a connection does not need a kind (`DescribesMappingNeeds`) gets null for
 * it instead.
 */
class AccountingMappings
{
    /** The key `DescribesMappingNeeds::mappingNeeds()` uses for each kind of mapping. */
    public const NEED_KEYS = [
        MappingKind::SALES_ACCOUNT   => 'sales_account',
        MappingKind::PAYMENT_ACCOUNT => 'payment_accounts',
        MappingKind::TAX_RATE        => 'tax_rates',
    ];

    /** The cached provider list each kind of mapping points into. */
    public const REFERENCE_KINDS = [
        MappingKind::SALES_ACCOUNT   => ReferenceKind::ACCOUNT,
        MappingKind::PAYMENT_ACCOUNT => ReferenceKind::ACCOUNT,
        MappingKind::TAX_RATE        => ReferenceKind::TAX_RATE,
    ];

    /** @var Collection<int, AccountingMapping>|null */
    protected ?Collection $mappings = null;

    /** @var array<string, bool>|null */
    protected ?array $needs = null;

    /** @var array<string, true>|null `kind|external_id` of every cached row the provider no longer lists */
    protected ?array $archived = null;

    final public function __construct(protected AccountingConnection $connection)
    {
    }

    public static function for(AccountingConnection $connection): static
    {
        return new static($connection);
    }

    /**
     * The account invoice lines are posted to.
     *
     * @throws AccountingSyncException when none is chosen and the connection needs one
     */
    public function salesAccount(): ?AccountingMapping
    {
        return $this->resolve(MappingKind::SALES_ACCOUNT, [''], 'Choose a sales account');
    }

    /**
     * The account a payment lands in: the one chosen for its method, else the default.
     *
     * @param string|null $method the payment's `payment_method`
     *
     * @throws AccountingSyncException when neither is chosen and the connection needs one
     */
    public function paymentAccount(?string $method = null): ?AccountingMapping
    {
        $method  = (string) $method;
        $message = $method === '' ? 'Choose a default payment account' : 'Choose an account for ' . mb_strtolower(PaymentMethods::label($method)) . ' payments';

        return $this->resolve(MappingKind::PAYMENT_ACCOUNT, array_unique([$method, '']), $message);
    }

    /**
     * The provider's tax rate for a tax percentage.
     *
     * @param float|string $percentage as on an invoice line (`7.5`, `'7.50'`, `0`)
     *
     * @throws AccountingSyncException when it is not mapped and the connection needs tax rates
     */
    public function taxRate(float|string $percentage): ?AccountingMapping
    {
        $key = static::taxKey($percentage);

        return $this->resolve(MappingKind::TAX_RATE, [$key], "Map tax {$key}%");
    }

    /**
     * The mapping saved for a kind and local key, whether or not it is still usable.
     */
    public function find(string $kind, string $localKey = ''): ?AccountingMapping
    {
        return $this->all()->first(fn (AccountingMapping $mapping) => $mapping->kind === $kind && (string) $mapping->local_key === $localKey && !empty($mapping->external_id));
    }

    /**
     * Whether this connection needs a kind of mapping at all (`MappingKind`).
     */
    public function needs(string $kind): bool
    {
        if ($this->needs === null) {
            $registry = app(AccountingProviderRegistry::class);
            $provider = $registry->has($this->connection->provider) ? $registry->get($this->connection->provider) : null;
            $declared = $provider instanceof DescribesMappingNeeds ? $provider->mappingNeeds($this->connection) : [];

            foreach (static::NEED_KEYS as $mappingKind => $needKey) {
                $this->needs[$mappingKind] = (bool) ($declared[$needKey] ?? true);
            }
        }

        return $this->needs[$kind] ?? true;
    }

    /**
     * Whether a mapping points at something the provider no longer lists (an archived account).
     */
    public function isArchived(AccountingMapping $mapping): bool
    {
        if ($this->archived === null) {
            $this->archived = AccountingReference::query()
                ->where('connection_uuid', $this->connection->uuid)
                ->where('active', false)
                ->get(['kind', 'external_id'])
                ->mapWithKeys(fn (AccountingReference $row) => [$row->kind . '|' . $row->external_id => true])
                ->all();
        }

        return isset($this->archived[(static::REFERENCE_KINDS[$mapping->kind] ?? '') . '|' . $mapping->external_id]);
    }

    /**
     * A tax percentage as a mapping's local key: no trailing zeros (`'7.5'`, `'20'`, `'0'`).
     */
    public static function taxKey(float|string $percentage): string
    {
        $key = rtrim(rtrim(number_format((float) $percentage, 4, '.', ''), '0'), '.');

        return $key === '-0' ? '0' : $key;
    }

    /**
     * The first usable mapping among the local keys, or what to do about there being none.
     *
     * @param string[] $localKeys in order of preference
     */
    protected function resolve(string $kind, array $localKeys, string $message): ?AccountingMapping
    {
        foreach ($localKeys as $localKey) {
            $mapping = $this->find($kind, $localKey);
            if (!$mapping) {
                continue;
            }
            if (!$this->isArchived($mapping)) {
                return $mapping;
            }
            // Chosen, but archived there since: say so rather than "choose one".
            $message = ($mapping->label ?: $mapping->external_code ?: 'The mapped ' . str_replace('_', ' ', $kind)) . ' is no longer available there. ' . $message;
            break;
        }

        if (!$this->needs($kind)) {
            return null;
        }

        throw AccountingSyncException::fixMapping($message, 'unmapped_' . $kind);
    }

    /**
     * @return Collection<int, AccountingMapping>
     */
    protected function all(): Collection
    {
        return $this->mappings ??= AccountingMapping::query()->where('connection_uuid', $this->connection->uuid)->get();
    }
}
