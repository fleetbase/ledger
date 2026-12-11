<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Support\PaymentMethods;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The mapping screen: what the user chose, what they still have to choose, and saving it.
 */
class MappingService
{
    public function __construct(protected AccountingProviderRegistry $providers, protected SyncQueue $queue)
    {
    }

    /**
     * Every mapping saved for a connection.
     *
     * @return Collection<int, AccountingMapping>
     */
    public function list(AccountingConnection $connection): Collection
    {
        return AccountingMapping::query()->where('connection_uuid', $connection->uuid)->orderBy('kind')->orderBy('local_key')->get();
    }

    /**
     * Save mapping choices: `[['kind' => , 'local_key' => , 'external_id' => , 'external_code' => , 'label' => ], ...]`.
     *
     * A row with an empty `external_id` removes that mapping. An `external_id` is checked against
     * the cached provider list whenever the cache has that list. All rows are checked before any
     * is written. Jobs that were blocked on a mapping are queued again afterwards.
     *
     * @param array<int, array<string, mixed>> $mappings
     *
     * @return Collection<int, AccountingMapping> the connection's mappings after saving
     *
     * @throws \InvalidArgumentException with what is wrong with a row
     */
    public function save(AccountingConnection $connection, array $mappings): Collection
    {
        $rows = array_map(fn ($mapping) => $this->validated($connection, (array) $mapping), array_values($mappings));

        DB::transaction(function () use ($connection, $rows) {
            foreach ($rows as $row) {
                $existing = AccountingMapping::query()
                    ->where('connection_uuid', $connection->uuid)
                    ->where('kind', $row['kind'])
                    ->where('local_key', $row['local_key'])
                    ->first();

                if ($row['external_id'] === null) {
                    // Deleted for good: a soft-deleted row would keep the unique key taken.
                    $existing?->forceDelete();
                    continue;
                }

                $mapping = $existing ?? new AccountingMapping(['company_uuid' => $connection->company_uuid, 'connection_uuid' => $connection->uuid, 'kind' => $row['kind'], 'local_key' => $row['local_key']]);
                $mapping->fill([
                    'external_id'   => $row['external_id'],
                    'external_code' => $row['external_code'],
                    'label'         => $row['label'],
                    'is_default'    => $row['kind'] === MappingKind::PAYMENT_ACCOUNT && $row['local_key'] === '',
                ])->save();
            }
        });

        $this->queue->releaseBlocked($connection);

        return $this->list($connection);
    }

    /**
     * What the mapping screen has to offer a choice for: whether a sales account is needed,
     * every payment method (Ledger's own, extensions', and any other the company's payments
     * used), and every tax percentage on the company's invoice lines. A kind the provider says
     * this connection does not need comes back empty.
     *
     * @return array{sales_account: bool, payment_methods: array<int, array{key: string, label: string}>, tax_rates: string[]}
     */
    public function needed(AccountingConnection $connection): array
    {
        $needs = AccountingMappings::for($connection);

        return [
            'sales_account'   => $needs->needs(MappingKind::SALES_ACCOUNT),
            'payment_methods' => $needs->needs(MappingKind::PAYMENT_ACCOUNT) ? $this->paymentMethods($connection) : [],
            'tax_rates'       => $needs->needs(MappingKind::TAX_RATE) ? $this->taxRates($connection) : [],
        ];
    }

    /**
     * What still has to be chosen before everything can sync, each with the sentence the sync
     * log would show: `[['kind' => , 'local_key' => , 'message' => ], ...]`. A payment method is
     * only missing while there is no default payment account either.
     *
     * @return array<int, array{kind: string, local_key: string, message: string}>
     */
    public function missing(AccountingConnection $connection): array
    {
        $needed   = $this->needed($connection);
        $mappings = AccountingMappings::for($connection);
        $wanted   = [];

        if ($needed['sales_account']) {
            $wanted[] = [MappingKind::SALES_ACCOUNT, '', fn () => $mappings->salesAccount()];
        }
        foreach ($needed['payment_methods'] as $method) {
            $wanted[] = [MappingKind::PAYMENT_ACCOUNT, $method['key'], fn () => $mappings->paymentAccount($method['key'])];
        }
        foreach ($needed['tax_rates'] as $rate) {
            $wanted[] = [MappingKind::TAX_RATE, $rate, fn () => $mappings->taxRate($rate)];
        }

        $missing = [];
        foreach ($wanted as [$kind, $localKey, $resolve]) {
            try {
                $resolve();
            } catch (AccountingSyncException $e) {
                $missing[] = ['kind' => $kind, 'local_key' => $localKey, 'message' => $e->getMessage()];
            }
        }

        return $missing;
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    protected function paymentMethods(AccountingConnection $connection): array
    {
        $used = Transaction::query()
            ->where('company_uuid', $connection->company_uuid)
            ->where('type', 'invoice_payment')
            ->whereNotNull('payment_method')
            ->distinct()
            ->pluck('payment_method')
            ->all();

        // A payment that came from a provider carries the provider's key as its method, and is
        // never sent back: it needs no account.
        $keys = array_diff(array_unique(array_merge(array_keys(PaymentMethods::all()), $used)), $this->providers->keys(), ['']);

        return array_values(array_map(fn (string $key) => ['key' => $key, 'label' => PaymentMethods::label($key)], $keys));
    }

    /**
     * @return string[]
     */
    protected function taxRates(AccountingConnection $connection): array
    {
        $invoices = Invoice::query()->setEagerLoads([])->select('uuid')->where('company_uuid', $connection->company_uuid);

        return InvoiceItem::query()
            ->whereIn('invoice_uuid', $invoices)
            ->distinct()
            ->pluck('tax_rate')
            ->map(fn ($rate) => AccountingMappings::taxKey((string) $rate))
            ->unique()
            ->sortBy(fn (string $rate) => (float) $rate)
            ->values()
            ->all();
    }

    /**
     * One row of a save, checked and normalised.
     *
     * @param array<string, mixed> $mapping
     *
     * @return array{kind: string, local_key: string, external_id: ?string, external_code: ?string, label: ?string}
     */
    protected function validated(AccountingConnection $connection, array $mapping): array
    {
        $kind = (string) ($mapping['kind'] ?? '');
        if (!in_array($kind, MappingKind::ALL, true)) {
            throw new \InvalidArgumentException("[{$kind}] is not a kind of mapping.");
        }

        $localKey = trim((string) ($mapping['local_key'] ?? ''));
        if ($kind === MappingKind::SALES_ACCOUNT) {
            $localKey = '';
        }
        if ($kind === MappingKind::TAX_RATE) {
            if (!is_numeric($localKey)) {
                throw new \InvalidArgumentException('A tax rate mapping needs the tax percentage it is for.');
            }
            $localKey = AccountingMappings::taxKey($localKey);
        }

        $externalId = trim((string) ($mapping['external_id'] ?? ''));
        $row        = [
            'kind'          => $kind,
            'local_key'     => $localKey,
            'external_id'   => $externalId === '' ? null : $externalId,
            'external_code' => static::text($mapping['external_code'] ?? null),
            'label'         => static::text($mapping['label'] ?? null),
        ];

        if ($row['external_id'] === null) {
            return $row;
        }

        // Only checked when the provider's list is cached: without it there is nothing to check against.
        $cached = AccountingReference::query()->where('connection_uuid', $connection->uuid)->where('kind', AccountingMappings::REFERENCE_KINDS[$kind]);
        if ((clone $cached)->exists()) {
            $reference = $cached->where('external_id', $row['external_id'])->first();
            if (!$reference || !$reference->active) {
                $what = $row['label'] ?? $row['external_code'] ?? $row['external_id'];

                throw new \InvalidArgumentException($reference ? "{$what} is no longer available there. Choose another." : "{$what} is not in the list from the provider. Refresh the list and choose again.");
            }
            $row['external_code'] ??= $reference->code;
            $row['label'] ??= $reference->name;
        }

        return $row;
    }

    protected static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
