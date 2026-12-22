<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Ledger\Http\Controllers\LedgerResourceController;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Services\CreditNoteService;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Support\InvoicePdf;
use Fleetbase\Ledger\Support\OrderBilling;
use Fleetbase\Ledger\Support\Permissions;
use Fleetbase\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Billing work that is about more than one invoice: orders to bill, reminders and files for
 * several, statements, saved charges, and credit a customer kept. Each is guarded by the invoice
 * permission of what it does.
 */
class InvoiceBillingController extends LedgerResourceController
{
    /** The most one request works on. */
    public const MOST = 50;

    public const CHARGES = 'ledger.saved-charges';

    /** @var string */
    public $resource = 'invoice';

    public function __construct(protected InvoiceService $invoices)
    {
    }

    /**
     * Delivered orders without an invoice, the latest first, each with the lines it would be billed as.
     *
     * GET /invoices/orders-to-bill
     */
    #[SkipAuthorizationCheck]
    public function ordersToBill(Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('create-from-order')) {
            return response()->error($why, 403);
        }
        $waiting = OrderBilling::waiting((string) session('company'), $request->only(['query', 'customer']));
        $orders  = (clone $waiting)->with(['customer', 'trackingNumber.statuses', 'purchaseRate.serviceQuote.items', 'payload.entities'])->latest('orders.updated_at')->limit(max(1, min(100, $request->integer('limit', self::MOST))))->get();

        return response()->json([
            'orders' => $orders->map(function (Order $order) {
                $lines = $this->invoices->linesFor($order);

                return [
                    'id'            => $order->uuid,
                    'public_id'     => $order->public_id,
                    'label'         => OrderBilling::label($order),
                    'customer_uuid' => $order->customer_uuid,
                    'customer_name' => data_get($order, 'customer.name'),
                    'delivered_at'  => $this->deliveredAt($order),
                    'amount'        => (int) collect($lines)->sum(fn ($line) => (int) $line['amount'] + (int) $line['tax_amount']),
                    'currency'      => $this->invoices->currencyFor($order),
                    'lines'         => $lines,
                ];
            })->values(),
            'total'  => $waiting->count(),
        ]);
    }

    /**
     * A draft for each order, or one for all of them with `together`.
     *
     * POST /invoices/bill-orders
     */
    #[SkipAuthorizationCheck]
    public function billOrders(Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('create-from-order')) {
            return response()->error($why, 403);
        }
        $request->validate(['orders' => 'required|array|min:1|max:' . self::MOST, 'orders.*' => 'string', 'together' => 'nullable|boolean']);
        $ids    = (array) $request->input('orders');
        $orders = OrderBilling::waiting((string) session('company'))->whereIn('orders.uuid', $ids)->with(['trackingNumber', 'purchaseRate.serviceQuote.items', 'payload.entities'])->get();
        if ($orders->isEmpty()) {
            return response()->error('These orders were billed already, or are not delivered yet.', 422);
        }

        $made   = [];
        $failed = [];
        foreach ($request->boolean('together') ? [$orders] : $orders->map(fn ($order) => collect([$order])) as $group) {
            try {
                $invoice = $this->invoices->createFromOrders($group);
                $made[]  = ['id' => $invoice->uuid, 'public_id' => $invoice->public_id, 'number' => $invoice->number];
            } catch (\InvalidArgumentException $refused) {
                $failed[] = ['label' => OrderBilling::label($group->first()), 'error' => $refused->getMessage()];
            } catch (\Throwable $e) {
                report($e);
                $failed[] = ['label' => OrderBilling::label($group->first()), 'error' => 'No invoice was made. Try again.'];
            }
        }
        if (!$made) {
            return response()->error($failed[0]['error'], 422);
        }

        return response()->json(['invoices' => $made, 'failed' => $failed, 'skipped' => count(array_unique($ids)) - $orders->count()]);
    }

    /**
     * Keep an order out of the orders to bill, or put it back with `is_billable`.
     *
     * POST /invoices/not-billable
     */
    #[SkipAuthorizationCheck]
    public function notBillable(Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('create-from-order')) {
            return response()->error($why, 403);
        }
        $request->validate(['order' => 'required|string', 'is_billable' => 'nullable|boolean']);
        $order = Order::where('company_uuid', session('company'))->where('uuid', $request->input('order'))->firstOrFail();
        $meta  = (array) $order->meta;
        unset($meta[OrderBilling::NOT_BILLABLE]);
        if (!$request->boolean('is_billable')) {
            $meta[OrderBilling::NOT_BILLABLE] = now()->toIso8601String();
        }
        $order->meta = $meta;
        // Nothing about the delivery changed, so nobody is told it did.
        $order->saveQuietly();

        return response()->json(['ok' => true]);
    }

    /**
     * Email several: drafts are sent, ones that are out get a reminder.
     *
     * POST /invoices/send-several
     */
    #[SkipAuthorizationCheck]
    public function sendSeveral(Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('send')) {
            return response()->error($why, 403);
        }
        $sent   = [];
        $failed = [];
        foreach ($this->several($request) as $invoice) {
            try {
                $this->invoices->send($invoice, ['user_uuid' => session('user')]);
                $sent[] = ['id' => $invoice->uuid, 'number' => $invoice->number, 'customer' => data_get($invoice, 'customer.name')];
            } catch (\InvalidArgumentException $refused) {
                $failed[] = ['id' => $invoice->uuid, 'number' => $invoice->number, 'error' => $refused->getMessage()];
            } catch (\Throwable $e) {
                report($e);
                $failed[] = ['id' => $invoice->uuid, 'number' => $invoice->number, 'error' => 'The mail server did not take it.'];
            }
        }

        return response()->json(['sent' => $sent, 'failed' => $failed]);
    }

    /**
     * Several invoices as PDFs in one zip file.
     *
     * POST /invoices/pdf-several
     */
    #[SkipAuthorizationCheck]
    public function pdfSeveral(Request $request)
    {
        if ($why = Permissions::refusal('render-pdf')) {
            return response()->error($why, 403);
        }
        $invoices = $this->several($request);
        if ($invoices->isEmpty()) {
            return response()->error('None of these invoices were found.', 404);
        }

        $path = tempnam(sys_get_temp_dir(), 'invoices');
        $zip  = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $names = [];
        foreach ($invoices as $invoice) {
            $name = InvoicePdf::filename($invoice);
            // Two may share a number: neither overwrites the other
            $names[$name] = ($names[$name] ?? 0) + 1;
            $zip->addFromString($names[$name] > 1 ? Str::replaceLast('.pdf', "-{$names[$name]}.pdf", $name) : $name, InvoicePdf::make($invoice)->output());
        }
        $zip->close();

        return response()->download($path, 'invoices.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * Email a customer everything they still owe.
     *
     * POST /invoices/send-statement
     */
    #[SkipAuthorizationCheck]
    public function sendStatement(Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('send')) {
            return response()->error($why, 403);
        }
        $request->validate(['customer' => 'required|string', 'to' => 'nullable|email', 'message' => 'nullable|string|max:5000']);
        $invoices = Invoice::where('company_uuid', session('company'))
            ->where('customer_uuid', $request->input('customer'))
            ->whereIn('status', Invoice::OPEN_STATUSES)
            ->where('balance', '>', 0)
            ->orderBy('due_date')
            ->limit(200)
            ->get();

        return $this->emailed(fn () => $this->invoices->sendStatement($invoices, $request->input('to'), $request->input('message'), session('user')));
    }

    /**
     * Email the customer a receipt for what they paid.
     *
     * POST /invoices/{id}/send-receipt
     */
    #[SkipAuthorizationCheck]
    public function sendReceipt(string $id, Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('send')) {
            return response()->error($why, 403);
        }
        $request->validate(['to' => 'nullable|email']);
        $invoice = $this->invoice($id);

        return $this->emailed(fn () => $this->invoices->sendReceipt($invoice, $request->input('to'), null, session('user')));
    }

    /**
     * Credit the invoice's customer kept, and what of it the invoice can use.
     *
     * GET /invoices/{id}/kept-credit
     */
    #[SkipAuthorizationCheck]
    public function keptCredit(string $id, CreditNoteService $credits): JsonResponse
    {
        if ($why = Permissions::refusal('view')) {
            return response()->error($why, 403);
        }

        return response()->json($credits->keptFor($this->invoice($id)));
    }

    /**
     * Pay an invoice with credit its customer kept.
     *
     * POST /invoices/{id}/use-credit
     */
    #[SkipAuthorizationCheck]
    public function useCredit(string $id, Request $request, CreditNoteService $credits): JsonResponse
    {
        if ($why = Permissions::refusal('record-payment')) {
            return response()->error($why, 403);
        }
        $request->validate(['amount' => 'nullable|integer|min:1']);
        try {
            $invoice = $credits->useKept($this->invoice($id), $request->filled('amount') ? $request->integer('amount') : null);
        } catch (\InvalidArgumentException $refused) {
            return response()->error($refused->getMessage(), 422);
        }

        return response()->json($credits->keptFor($invoice) + ['status' => $invoice->status, 'balance' => (int) $invoice->balance]);
    }

    /**
     * Charges kept to be put on invoices again.
     *
     * GET /invoices/saved-charges
     */
    #[SkipAuthorizationCheck]
    public function savedCharges(): JsonResponse
    {
        if ($why = Permissions::refusal('view')) {
            return response()->error($why, 403);
        }

        return response()->json(['charges' => array_values((array) Setting::lookupCompany(self::CHARGES, []))]);
    }

    /**
     * Keep the list of saved charges as given.
     *
     * POST /invoices/saved-charges
     */
    #[SkipAuthorizationCheck]
    public function saveCharges(Request $request): JsonResponse
    {
        if ($why = Permissions::refusal('create')) {
            return response()->error($why, 403);
        }
        $request->validate([
            'charges'               => 'present|array|max:100',
            'charges.*.description' => 'required|string|max:500',
            'charges.*.unit_price'  => 'required|integer|min:0',
            'charges.*.tax_rate'    => 'nullable|numeric|min:0|max:100',
            'charges.*.currency'    => 'nullable|string|size:3',
        ]);
        $charges = array_map(fn ($charge) => [
            'id'          => data_get($charge, 'id') ?: (string) Str::uuid(),
            'description' => trim((string) data_get($charge, 'description')),
            'unit_price'  => (int) data_get($charge, 'unit_price'),
            'tax_rate'    => (float) data_get($charge, 'tax_rate', 0),
            'currency'    => data_get($charge, 'currency'),
        ], array_values((array) $request->input('charges')));
        Setting::configureCompany(self::CHARGES, $charges);

        return response()->json(['charges' => $charges]);
    }

    /**
     * What each customer owes and how late it is, the most owed first. Amounts in different
     * currencies are on lines of their own.
     *
     * GET /invoices/aging
     */
    #[SkipAuthorizationCheck]
    public function aging(): JsonResponse
    {
        if ($why = Permissions::refusal('list')) {
            return response()->error($why, 403);
        }
        $today    = Carbon::now()->startOfDay();
        $invoices = Invoice::withoutEagerLoads()
            ->where('company_uuid', session('company'))
            ->whereIn('status', Invoice::OPEN_STATUSES)
            ->where('balance', '>', 0)
            ->get(['uuid', 'customer_uuid', 'customer_type', 'currency', 'balance', 'due_date']);
        $rows     = $invoices->groupBy(fn (Invoice $invoice) => $invoice->customer_uuid . '|' . $invoice->currency)->map(function (Collection $group) use ($today) {
            $first = $group->first();
            $row   = ['customer_uuid' => $first->customer_uuid, 'customer_name' => null, 'customer_email' => null, 'currency' => $first->currency, 'count' => $group->count(), 'not_due' => 0, 'late_30' => 0, 'late_60' => 0, 'late_over' => 0, 'total' => 0];
            foreach ($group as $invoice) {
                $late = $invoice->due_date ? max(0, (int) $invoice->due_date->copy()->startOfDay()->diffInDays($today, false)) : 0;
                $row[$late === 0 ? 'not_due' : ($late <= 30 ? 'late_30' : ($late <= 60 ? 'late_60' : 'late_over'))] += (int) $invoice->balance;
                $row['total'] += (int) $invoice->balance;
            }

            return ['row' => $row, 'invoice' => $first];
        });
        // The names are asked for once for all of them
        \Illuminate\Database\Eloquent\Collection::make($rows->pluck('invoice')->all())->load('customer');

        return response()->json(['customers' => $rows->map(fn ($one) => [
            'customer_name'  => data_get($one['invoice'], 'customer.name'),
            'customer_email' => data_get($one['invoice'], 'customer.email'),
        ] + $one['row'])->sortByDesc('total')->values()]);
    }

    /** @return Collection<int, Invoice> the company's invoices named in the request's `ids` */
    private function several(Request $request): Collection
    {
        $request->validate(['ids' => 'required|array|min:1|max:' . self::MOST, 'ids.*' => 'string']);
        $ids = (array) $request->input('ids');

        return Invoice::where('company_uuid', session('company'))->where(fn ($query) => $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))->get();
    }

    private function invoice(string $id): Invoice
    {
        return Invoice::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** Runs something that emails a customer and says who it went to, or what stopped it. */
    private function emailed(callable $send): JsonResponse
    {
        try {
            return response()->json(['sent_to' => $send()]);
        } catch (\InvalidArgumentException $refused) {
            return response()->error($refused->getMessage(), 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->error('The email was not sent: the mail server did not take it.', 502);
        }
    }

    private function deliveredAt(Order $order): ?string
    {
        $status = $order->trackingNumber?->statuses?->filter(fn ($status) => strtoupper((string) $status->code) === 'COMPLETED')->sortByDesc('created_at')->first();

        return Carbon::parse($status?->created_at ?? $order->updated_at)->toIso8601String();
    }
}
