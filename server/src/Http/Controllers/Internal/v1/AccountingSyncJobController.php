<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Accounting sync › Log, and what the invoice screens ask: the queue's rows and their attempts,
 * retrying, a backfill, "Sync now", and each record's status in the accounting system.
 *
 *   GET  ledger/int/v1/accounting/connections/{id}/jobs?state=&local_type=&from=&to=&page=&limit=
 *   GET  ledger/int/v1/accounting/jobs/{id}
 *   POST ledger/int/v1/accounting/jobs/{id}/retry
 *   POST ledger/int/v1/accounting/connections/{id}/retry-failed
 *   GET  ledger/int/v1/accounting/connections/{id}/backfill?since=YYYY-MM-DD
 *   POST ledger/int/v1/accounting/connections/{id}/backfill
 *   POST ledger/int/v1/accounting/sync
 *   GET  ledger/int/v1/accounting/links?local_type=invoice&ids[]=
 *   POST ledger/int/v1/accounting/links/{id}/resolve
 */
class AccountingSyncJobController extends AccountingSyncBaseController
{
    protected const READS = ['jobs', 'job', 'backfillCount', 'links'];

    /** Connections a person can still queue work on: a paused or broken one keeps it until it is back. */
    protected const SYNCABLE = [
        AccountingConnection::STATUS_CONNECTED, AccountingConnection::STATUS_PAUSED, AccountingConnection::STATUS_NEEDS_RECONNECT,
    ];

    public function __construct(protected AccountingProviderRegistry $providers, protected SyncQueue $queue)
    {
    }

    public function jobs(Request $request, string $id): JsonResponse
    {
        $connection = $this->connection($id);
        $page       = max(1, (int) $request->input('page', 1));
        $limit      = min(100, max(1, (int) $request->input('limit', 25)));
        $from       = AccountingSyncController::date($request->input('from'), 'The from date');
        $to         = AccountingSyncController::date($request->input('to'), 'The to date');

        $query = AccountingSyncJob::query()
            ->where('connection_uuid', $connection->uuid)
            ->when($request->filled('state'), fn ($query) => $query->whereIn('state', (array) $request->input('state')))
            ->when($request->filled('local_type'), fn ($query) => $query->where('local_type', $request->input('local_type')))
            ->when($from, fn ($query) => $query->where('created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($to, fn ($query) => $query->where('created_at', '<=', Carbon::parse($to)->endOfDay()));

        $total  = (clone $query)->count();
        $jobs   = $query->orderByDesc('updated_at')->orderByDesc('id')->forPage($page, $limit)->get();
        $states = AccountingSyncJob::query()->where('connection_uuid', $connection->uuid)->selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state');

        return response()->json([
            'jobs'   => $this->presentJobs($jobs),
            'meta'   => ['total' => $total, 'page' => $page, 'limit' => $limit],
            'counts' => [
                'failed'  => (int) ($states[AccountingSyncJob::STATE_FAILED] ?? 0),
                'blocked' => (int) ($states[AccountingSyncJob::STATE_BLOCKED] ?? 0),
                'held'    => (int) ($states[AccountingSyncJob::STATE_HELD] ?? 0),
                // Everything on its way: waiting its turn, waiting on the provider, or being sent.
                'queued'  => (int) ($states[AccountingSyncJob::STATE_QUEUED] ?? 0) + (int) ($states[AccountingSyncJob::STATE_WAITING] ?? 0) + (int) ($states[AccountingSyncJob::STATE_RUNNING] ?? 0),
            ],
        ]);
    }

    public function job(Request $request, string $id): JsonResponse
    {
        $job  = $this->findJob($id);
        $link = $job->local_type && $job->local_uuid
            ? AccountingLink::query()->where('connection_uuid', $job->connection_uuid)->where('local_type', $job->local_type)->where('local_uuid', $job->local_uuid)->first()
            : null;

        return response()->json(['job' => array_merge($this->presentJobs(collect([$job]))[0], [
            'logs' => $job->logs()->orderBy('id')->get()->map(fn (AccountingSyncLog $log) => [
                'level'           => $log->level,
                'summary'         => $log->summary,
                'attempt'         => $log->attempt,
                'provider_status' => $log->provider_status,
                'provider_body'   => $log->provider_body,
                'correlation_id'  => $log->correlation_id,
                'duration_ms'     => $log->duration_ms,
                'created_at'      => $log->created_at,
            ])->all(),
            'link' => $link ? $this->presentLinks(collect([$link]))[0] : null,
        ])]);
    }

    public function retry(Request $request, string $id): JsonResponse
    {
        $job = $this->queue->retry($this->findJob($id), session('user'));

        return response()->json(['job' => $this->presentJobs(collect([$job]))[0]]);
    }

    public function retryFailed(Request $request, string $id): JsonResponse
    {
        return response()->json(['queued' => $this->queue->retryFailed($this->connection($id), session('user'))]);
    }

    public function backfillCount(Request $request, string $id): JsonResponse
    {
        $connection = $this->connection($id);

        return response()->json(['count' => $this->queue->backfillCount($connection, $this->since($request))]);
    }

    public function backfill(Request $request, string $id): JsonResponse
    {
        $connection = $this->connection($id);
        if (!in_array($connection->status, static::SYNCABLE, true)) {
            return $this->refuse('Connect the accounting system before sending invoices to it.');
        }

        return response()->json(['queued' => $this->queue->backfill($connection, $this->since($request), session('user'))]);
    }

    /**
     * Body: `{ local_type: 'invoice' | 'payment', id, provider? }`. Queues the record on every
     * accounting system the company is connected to, or only on the one named.
     */
    public function sync(Request $request): JsonResponse
    {
        $type   = (string) $request->input('local_type', AccountingLink::TYPE_INVOICE);
        $id     = (string) $request->input('id', '');
        $record = match ($type) {
            AccountingLink::TYPE_INVOICE => Invoice::query()->setEagerLoads([]),
            AccountingLink::TYPE_PAYMENT => Transaction::query()->where('type', 'invoice_payment'),
            default                      => throw new \InvalidArgumentException('Only invoices and payments can be synced by hand.'),
        };
        $uuid = $record->where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->value('uuid');
        if (!$uuid) {
            throw new ModelNotFoundException();
        }

        $connections = AccountingConnection::query()
            ->where('company_uuid', session('company'))
            ->whereIn('status', static::SYNCABLE)
            ->whereIn('provider', $this->providers->keys())
            ->when($request->filled('provider'), fn ($query) => $query->where('provider', $request->input('provider')))
            ->get();
        if ($connections->isEmpty()) {
            return $this->refuse('No accounting system is connected.');
        }

        $jobs = $connections->map(fn (AccountingConnection $connection) => $this->queue->syncNow($connection, $type, $uuid, session('user')));

        return response()->json(['jobs' => $this->presentJobs($jobs)]);
    }

    /**
     * The status of a page of records in every accounting system the company uses. `ids[]` are
     * uuids, or for invoices public ids.
     */
    public function links(Request $request): JsonResponse
    {
        $type = (string) $request->input('local_type', AccountingLink::TYPE_INVOICE);
        $ids  = array_values(array_filter((array) $request->input('ids', []), fn ($id) => is_string($id) && $id !== ''));
        if ($ids === []) {
            return response()->json(['links' => []]);
        }

        if ($type === AccountingLink::TYPE_INVOICE) {
            $ids = array_merge($ids, Invoice::query()->setEagerLoads([])->where('company_uuid', session('company'))->whereIn('public_id', $ids)->pluck('uuid')->all());
        }

        $links = AccountingLink::query()
            ->where('company_uuid', session('company'))
            ->where('local_type', $type)
            ->whereIn('local_uuid', $ids)
            ->get();

        return response()->json(['links' => $this->presentLinks($links)]);
    }

    /**
     * Body: `{ action: 'overwrite' | 'stop' | 'recreate' }`.
     */
    public function resolveLink(Request $request, string $id): JsonResponse
    {
        $link = AccountingLink::query()->where('company_uuid', session('company'))->where('uuid', $id)->firstOrFail();
        $link = $this->queue->resolve($link, (string) $request->input('action', ''), session('user'));

        return response()->json(['link' => $this->presentLinks(collect([$link]))[0]]);
    }

    /**
     * @throws ModelNotFoundException
     */
    protected function findJob(string $id): AccountingSyncJob
    {
        return AccountingSyncJob::query()
            ->where('company_uuid', session('company'))
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->firstOrFail();
    }

    /**
     * @throws \InvalidArgumentException when the request has no usable `since`
     */
    protected function since(Request $request): string
    {
        return AccountingSyncController::date($request->input('since'), 'The date to send invoices from')
            ?? throw new \InvalidArgumentException('Choose the date to send invoices from (YYYY-MM-DD).');
    }

    /**
     * Rows of the queue as the log shows them, each with the record it is about.
     *
     * @param Collection<int, AccountingSyncJob> $jobs
     *
     * @return array<int, array<string, mixed>>
     */
    protected function presentJobs(Collection $jobs): array
    {
        $records = $this->records($jobs);

        return $jobs->map(fn (AccountingSyncJob $job) => [
            'id'              => $job->public_id,
            'action'          => $job->action,
            'local_type'      => $job->local_type,
            'local_uuid'      => $job->local_uuid,
            'state'           => $job->state,
            'attempts'        => (int) $job->attempts,
            'next_attempt_at' => $job->next_attempt_at,
            'error_class'     => $job->error_class,
            'error_code'      => $job->error_code,
            'error_message'   => $job->error_message,
            'triggered_by'    => $job->triggered_by,
            'started_at'      => $job->started_at,
            'finished_at'     => $job->finished_at,
            'created_at'      => $job->created_at,
            'updated_at'      => $job->updated_at,
            'record'          => $records[$job->local_type . ':' . $job->local_uuid] ?? null,
        ])->values()->all();
    }

    /**
     * What each row is about, for the log: `['invoice:<uuid>' => ['type' => , 'id' => , 'label' => ]]`.
     * Looked up a page at a time, not a row at a time.
     *
     * @param Collection<int, AccountingSyncJob> $jobs
     *
     * @return array<string, array{type: string, id: ?string, label: ?string}>
     */
    protected function records(Collection $jobs): array
    {
        $uuids    = fn (string $type) => $jobs->where('local_type', $type)->pluck('local_uuid')->filter()->unique()->values()->all();
        $payments = $uuids(AccountingLink::TYPE_PAYMENT) ? Transaction::query()->whereIn('uuid', $uuids(AccountingLink::TYPE_PAYMENT))->get(['uuid', 'public_id', 'subject_uuid']) : collect();
        $wanted   = array_merge($uuids(AccountingLink::TYPE_INVOICE), $payments->pluck('subject_uuid')->filter()->all());
        $invoices = $wanted ? Invoice::query()->setEagerLoads([])->withTrashed()->whereIn('uuid', $wanted)->get(['uuid', 'public_id', 'number'])->keyBy('uuid') : collect();
        $records  = [];

        foreach ($uuids(AccountingLink::TYPE_INVOICE) as $uuid) {
            $invoice = $invoices->get($uuid);

            $records[AccountingLink::TYPE_INVOICE . ':' . $uuid] = ['type' => AccountingLink::TYPE_INVOICE, 'id' => $invoice?->public_id, 'label' => $invoice?->number];
        }
        foreach ($payments as $payment) {
            $number = $invoices->get($payment->subject_uuid)?->number;

            $records[AccountingLink::TYPE_PAYMENT . ':' . $payment->uuid] = ['type' => AccountingLink::TYPE_PAYMENT, 'id' => $payment->public_id, 'label' => $number ? "Payment on {$number}" : 'Payment'];
        }
        foreach ($uuids(AccountingLink::TYPE_CUSTOMER) as $uuid) {
            $records[AccountingLink::TYPE_CUSTOMER . ':' . $uuid] = ['type' => AccountingLink::TYPE_CUSTOMER, 'id' => $uuid, 'label' => 'Customer'];
        }

        return $records;
    }

    /**
     * Links as the invoice list and details show them, with where to open the record there.
     *
     * @param Collection<int, AccountingLink> $links
     *
     * @return array<int, array<string, mixed>>
     */
    protected function presentLinks(Collection $links): array
    {
        $connections = AccountingConnection::query()->whereIn('uuid', $links->pluck('connection_uuid')->unique()->all())->get()->keyBy('uuid');

        return $links->map(function (AccountingLink $link) use ($connections) {
            $connection = $connections->get($link->connection_uuid);
            $provider   = $connection && $this->providers->has($connection->provider) ? $this->providers->get($connection->provider) : null;

            return [
                'id'              => $link->uuid,
                'local_type'      => $link->local_type,
                'local_uuid'      => $link->local_uuid,
                'provider'        => $connection?->provider,
                'connection_id'   => $connection?->public_id,
                'state'           => $link->state,
                'state_reason'    => $link->state_reason,
                'external_id'     => $link->external_id,
                'external_number' => $link->external_number,
                'external_url'    => $provider && $link->external_id ? $provider->deepLink($connection, $link) : $link->external_url,
                'last_synced_at'  => $link->last_synced_at,
            ];
        })->values()->all();
    }
}
