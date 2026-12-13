<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Ledger\Accounting\Services\MappingService;
use Fleetbase\Ledger\Accounting\Services\ReferenceService;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Accounting sync › Mapping: which account and tax rate in the accounting system each thing in
 * Ledger goes to, and the provider's lists the dropdowns are filled from.
 *
 *   GET  ledger/int/v1/accounting/connections/{id}/mappings
 *   PUT  ledger/int/v1/accounting/connections/{id}/mappings
 *   GET  ledger/int/v1/accounting/connections/{id}/reference?kind=
 *   POST ledger/int/v1/accounting/connections/{id}/reference/refresh
 */
class AccountingSyncMappingController extends AccountingSyncBaseController
{
    protected const READS = ['mappings', 'reference'];

    public function __construct(protected MappingService $mappingService, protected ReferenceService $referenceService)
    {
    }

    public function mappings(Request $request, string $id): JsonResponse
    {
        return $this->mappingsResponse($this->connection($id));
    }

    /**
     * Body: `{ mappings: [{ kind, local_key, external_id, external_code, label }] }`. A row with an
     * empty `external_id` removes that mapping.
     */
    public function saveMappings(Request $request, string $id): JsonResponse
    {
        $connection = $this->connection($id);
        $mappings   = $request->input('mappings');
        if (!is_array($mappings)) {
            return $this->refuse('Send the mappings as a list.');
        }

        $this->mappingService->save($connection, $mappings);

        return $this->mappingsResponse($connection);
    }

    public function reference(Request $request, string $id): JsonResponse
    {
        return $this->referenceResponse($this->connection($id), $request->input('kind'));
    }

    /**
     * Body: `{ kind? }`. Without a kind every list is fetched again.
     */
    public function refreshReference(Request $request, string $id): JsonResponse
    {
        $connection = $this->connection($id);
        $kind       = $request->input('kind');
        $kind       = is_string($kind) && $kind !== '' ? $kind : null;

        $this->referenceService->refresh($connection, $kind);

        return $this->referenceResponse($connection, $kind);
    }

    protected function mappingsResponse(AccountingConnection $connection): JsonResponse
    {
        return response()->json([
            'mappings' => $this->mappingService->list($connection)->map(fn (AccountingMapping $mapping) => [
                'kind'          => $mapping->kind,
                'local_key'     => (string) $mapping->local_key,
                'external_id'   => $mapping->external_id,
                'external_code' => $mapping->external_code,
                'label'         => $mapping->label,
            ])->all(),
            'needed'   => $this->mappingService->needed($connection),
            'missing'  => $this->mappingService->missing($connection),
        ]);
    }

    protected function referenceResponse(AccountingConnection $connection, mixed $kind): JsonResponse
    {
        $kind = is_string($kind) && $kind !== '' ? $kind : null;

        return response()->json([
            'reference'  => $this->referenceService->list($connection, $kind)->map(fn (AccountingReference $row) => [
                'kind'        => $row->kind,
                'external_id' => $row->external_id,
                'code'        => $row->code,
                'name'        => $row->name,
                'type'        => $row->type,
                'active'      => (bool) $row->active,
                'data'        => (object) ($row->data ?? []),
            ])->all(),
            'fetched_at' => $this->referenceService->fetchedAt($connection, $kind),
        ]);
    }
}
