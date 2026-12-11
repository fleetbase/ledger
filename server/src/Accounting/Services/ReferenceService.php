<?php

namespace Fleetbase\Ledger\Accounting\Services;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingReference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The provider's lists (accounts, tax rates, currencies, the organisation), cached for the
 * mapping screens so a dropdown never waits on the provider.
 */
class ReferenceService
{
    public function __construct(protected AccountingProviderRegistry $providers, protected ConnectionManager $connections)
    {
    }

    /**
     * Fetch one kind of list from the provider, or every kind, and bring the cache in step: rows
     * are added or updated, and a row the provider no longer returns is kept but marked inactive,
     * so a mapping that points at it can say "archived" instead of going blank.
     *
     * @param string|null $kind one of `ReferenceKind`, or null for all
     *
     * @return int how many rows the provider returned
     *
     * @throws \InvalidArgumentException when the kind is not one Ledger caches
     * @throws AccountingSyncException   when the provider call failed (a reauthorise-class failure
     *                                   also marks the connection `needs_reconnect`)
     */
    public function refresh(AccountingConnection $connection, ?string $kind = null): int
    {
        if ($kind !== null && !in_array($kind, ReferenceKind::ALL, true)) {
            throw new \InvalidArgumentException("[{$kind}] is not a list Ledger keeps.");
        }

        $provider = $this->providers->get($connection->provider);
        $returned = 0;

        try {
            $this->connections->freshCredential($connection);

            foreach ($kind === null ? ReferenceKind::ALL : [$kind] as $each) {
                $returned += $this->store($connection, $each, $provider->fetchReferenceData($connection, $each));
            }
        } catch (\Throwable $e) {
            $error = $this->connections->failed($connection, $e);

            throw $e instanceof AccountingSyncException ? $e : new AccountingSyncException($error, $e);
        }

        return $returned;
    }

    /**
     * The cached rows of one kind, or of every kind, in the order a dropdown lists them.
     *
     * @return Collection<int, AccountingReference>
     */
    public function list(AccountingConnection $connection, ?string $kind = null): Collection
    {
        return AccountingReference::query()
            ->where('connection_uuid', $connection->uuid)
            ->when($kind !== null && $kind !== '', fn ($query) => $query->where('kind', $kind))
            ->orderBy('kind')
            ->orderBy('code')
            ->orderBy('name')
            ->get();
    }

    /**
     * When the cache (of one kind, or any) was last fetched, or null when it never was.
     */
    public function fetchedAt(AccountingConnection $connection, ?string $kind = null): ?Carbon
    {
        $fetchedAt = AccountingReference::query()
            ->where('connection_uuid', $connection->uuid)
            ->when($kind !== null && $kind !== '', fn ($query) => $query->where('kind', $kind))
            ->max('fetched_at');

        return $fetchedAt ? Carbon::parse($fetchedAt) : null;
    }

    /**
     * @param ReferenceItem[] $items
     */
    protected function store(AccountingConnection $connection, string $kind, array $items): int
    {
        $now  = now();
        $seen = [];

        foreach ($items as $item) {
            $seen[] = $item->externalId;
            $row    = AccountingReference::query()->where('connection_uuid', $connection->uuid)->where('kind', $kind)->where('external_id', $item->externalId)->first()
                ?? new AccountingReference(['company_uuid' => $connection->company_uuid, 'connection_uuid' => $connection->uuid, 'kind' => $kind, 'external_id' => $item->externalId]);

            $row->fill([
                'code'       => $item->code,
                'name'       => $item->name,
                'type'       => $item->type,
                'data'       => $item->attributes ?: null,
                'active'     => $item->active,
                'fetched_at' => $now,
            ])->save();
        }

        AccountingReference::query()
            ->where('connection_uuid', $connection->uuid)
            ->where('kind', $kind)
            ->whereNotIn('external_id', $seen)
            ->update(['active' => false, 'fetched_at' => $now]);

        if ($kind === ReferenceKind::ORGANISATION) {
            $this->describeOrganisation($connection, $items);
        }

        return count($items);
    }

    /**
     * Keep the connection's own name, country and currency in step with the organisation the
     * provider describes: an authorisation often returns no more than its id and name.
     *
     * @param ReferenceItem[] $items
     */
    protected function describeOrganisation(AccountingConnection $connection, array $items): void
    {
        $organisation = collect($items)->first(fn (ReferenceItem $item) => $item->externalId === $connection->external_id) ?? (count($items) === 1 ? $items[0] : null);
        if (!$organisation) {
            return;
        }

        $connection->forceFill(array_filter([
            'external_name' => $organisation->name,
            'country'       => $organisation->attributes['country'] ?? null,
            'currency'      => $organisation->attributes['currency'] ?? null,
        ], fn ($value) => is_string($value) && $value !== ''))->save();
    }
}
