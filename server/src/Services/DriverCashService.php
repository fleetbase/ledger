<?php

namespace Fleetbase\Ledger\Services;

use Fleetbase\Ledger\Models\Account;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Journal;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cash on delivery in the books: the cash drivers hold (their float) and what they hand in
 * at the depot.
 *
 * Fleet-Ops owns the operational record: which orders were paid in cash, the hand-overs at
 * the depot, the desk's code and count (`Fleetbase\FleetOps\Support\CashHandovers`). Ledger
 * learns about it from two Fleet-Ops events and keeps double entries for it:
 *
 *   CashCollected       a driver took the cash an order asks for:
 *                         DEBIT  Cash held by drivers        CREDIT Cash on delivery collected
 *   CashHandoverSaved   the depot confirmed a hand-in (confirmed, short or over):
 *                         DEBIT  Cash in transit             CREDIT Cash held by drivers
 *                       and a difference, the counted amount against what the app says:
 *                         short  DEBIT  Cash over and short  CREDIT Cash held by drivers
 *                         over   DEBIT  Cash in transit      CREDIT Cash over and short
 *                       A hand-in questioned after it was posted is reversed.
 *   ... and once the depot has the cash it is no longer owed to anyone: it is recognised, for
 *   the amount actually received:
 *                       an order on a Ledger invoice with a balance settles it, through Ledger's
 *                       own payment path (`InvoiceService::recordPayment`):
 *                         DEBIT  Cash on delivery collected  CREDIT Accounts receivable
 *                       the rest is revenue:
 *                         DEBIT  Cash on delivery collected  CREDIT Cash on delivery revenue
 *                       short: what never arrived clears the liability against the difference
 *                         DEBIT  Cash on delivery collected  CREDIT Cash over and short
 *                       over:  the extra is revenue too
 *                         DEBIT  Cash over and short         CREDIT Cash on delivery revenue
 *                       Posted once per hand-in; questioned afterwards, it is reversed with the
 *                       hand-in, and an invoice it settled owes that amount again.
 *
 * An order completed with cash on delivery that the driver never recorded in the app has no
 * collection entry; it is posted when its hand-in is (marked `catch_up`), so the driver's
 * float always clears. Every entry carries the driver, the order or the hand-over in its meta.
 *
 * The organisation's driver cash limit (`ledger.driver-cash-settings`) is kept here too: who
 * is over it, telling dispatch, and keeping cash-on-delivery orders from those drivers.
 *
 * Nothing here runs without Fleet-Ops installed.
 */
class DriverCashService
{
    public const HANDOVER_CLASS = 'Fleetbase\\FleetOps\\Models\\CashHandover';
    public const SUPPORT_CLASS  = 'Fleetbase\\FleetOps\\Support\\CashHandovers';
    public const DRIVER_CLASS   = 'Fleetbase\\FleetOps\\Models\\Driver';
    public const ORDER_CLASS    = 'Fleetbase\\FleetOps\\Models\\Order';

    public const TYPE_COLLECTED          = 'cod_collected';
    public const TYPE_COLLECTED_REVERSAL = 'cod_collected_reversal';
    public const TYPE_HANDIN             = 'cash_handin';
    public const TYPE_HANDIN_DIFFERENCE  = 'cash_handin_difference';
    public const TYPE_HANDIN_REVERSAL    = 'cash_handin_reversal';
    public const TYPE_REVENUE            = 'cod_revenue';
    public const TYPE_REVENUE_DIFFERENCE = 'cod_revenue_difference';
    public const TYPE_REVENUE_REVERSAL   = 'cod_revenue_reversal';
    /** Ledger's own invoice payment type, as `InvoiceService::recordPayment` posts it. */
    public const TYPE_INVOICE_PAYMENT    = 'invoice_payment';

    /** Invoices that can't take a payment, as Ledger's own invoice pages have them. */
    public const UNPAYABLE_INVOICE_STATUSES = ['draft', 'paid', 'refunded', 'refund_pending', 'partial_refund_pending', 'void', 'cancelled', 'canceled'];

    /** Hand-overs the depot confirmed one way or the other, so the cash reached it. */
    public const POSTED_STATUSES = ['confirmed', 'short', 'over'];

    public const SETTINGS_KEY = 'ledger.driver-cash-settings';

    public const DEFAULT_SETTINGS = [
        // Most cash a driver may hold, in the smallest unit of `currency`; null is no limit.
        'limit'              => null,
        'currency'           => null,
        // "Near limit" from this share of the limit.
        'near_limit_percent' => 90,
        // When a driver goes over.
        'tell_dispatch'      => false,
        'stop_cod_offers'    => false,
    ];

    public function __construct(protected LedgerService $ledgerService, protected InvoiceService $invoiceService)
    {
    }

    public static function available(): bool
    {
        return class_exists(static::HANDOVER_CLASS) && class_exists(static::SUPPORT_CLASS);
    }

    /* -- Accounts. -------------------------------------------------------------- */

    public function driverFloatAccount(string $companyUuid): Account
    {
        return $this->systemAccount($companyUuid, 'CASH-DRIVERS', 'Cash held by drivers', Account::TYPE_ASSET, 'Cash on delivery drivers have collected and not yet handed in at the depot.');
    }

    public function inTransitAccount(string $companyUuid): Account
    {
        return $this->systemAccount($companyUuid, 'CASH-TRANSIT', 'Cash in transit', Account::TYPE_ASSET, 'Cash drivers handed in at the depot, on its way to the bank.');
    }

    public function collectedAccount(string $companyUuid): Account
    {
        return $this->systemAccount($companyUuid, 'COD-COLLECTED', 'Cash on delivery collected', Account::TYPE_LIABILITY, 'Cash customers paid drivers on delivery, to be matched to their invoices or paid on to the shipper.');
    }

    public function overShortAccount(string $companyUuid): Account
    {
        return $this->systemAccount($companyUuid, 'CASH-OVER-SHORT', 'Cash over and short', Account::TYPE_EXPENSE, 'Differences between the cash a driver handed in and what the app says they collected.');
    }

    public function revenueAccount(string $companyUuid): Account
    {
        return $this->systemAccount($companyUuid, 'COD-REVENUE', 'Cash on delivery revenue', Account::TYPE_REVENUE, 'Cash on delivery the depot received from drivers that no invoice was waiting for.');
    }

    protected function systemAccount(string $companyUuid, string $code, string $name, string $type, string $description): Account
    {
        return Account::firstOrCreate(
            ['company_uuid' => $companyUuid, 'code' => $code],
            ['name' => $name, 'type' => $type, 'description' => $description, 'is_system_account' => true, 'status' => 'active']
        );
    }

    /* -- Cash collected on an order. -------------------------------------------- */

    /**
     * The driver recorded (or took back) the cash an order asks for: post it to the driver's
     * float, or adjust or reverse what was posted. Once the order is in a hand-over the books
     * have moved on, and nothing changes here.
     */
    public function orderCashChanged($order, ?array $collected, $driver = null): void
    {
        if (data_get($order->meta, 'cash_handover')) {
            return;
        }

        $amount   = (int) ($collected['amount'] ?? 0);
        $existing = $this->activeCollection($order->uuid);

        if ($existing && $amount > 0 && (int) $existing->amount === $amount) {
            return;
        }

        DB::transaction(function () use ($order, $collected, $driver, $amount, $existing) {
            if ($existing) {
                $this->reverse($existing, static::TYPE_COLLECTED_REVERSAL, 'Cash on delivery changed - Order ' . $order->public_id);
            }
            if ($amount > 0) {
                $driverUuid = $driver?->uuid ?? $order->driver_assigned_uuid;
                $this->postCollection($order->company_uuid, $order->uuid, $order->public_id, $amount, $collected['currency'] ?? null, $driverUuid, $driver?->public_id, $driver?->name, isset($collected['at']) ? Carbon::parse($collected['at']) : now());
            }
        });
    }

    protected function postCollection(string $companyUuid, string $orderUuid, ?string $orderId, int $amount, ?string $currency, ?string $driverUuid, ?string $driverId, ?string $driverName, $at, bool $catchUp = false): Journal
    {
        return $this->ledgerService->createJournalEntry(
            $this->driverFloatAccount($companyUuid),
            $this->collectedAccount($companyUuid),
            $amount,
            'Cash on delivery collected - Order ' . ($orderId ?? $orderUuid) . ($driverName ? ' by ' . $driverName : ''),
            [
                'company_uuid' => $companyUuid,
                'currency'     => $currency ?: $this->companyCurrency($companyUuid),
                'journal_type' => static::TYPE_COLLECTED,
                'reference'    => $orderId,
                'entry_date'   => $at,
                'meta'         => array_filter([
                    'order_uuid'   => $orderUuid,
                    'order_id'     => $orderId,
                    'driver_uuid'  => $driverUuid,
                    'driver_id'    => $driverId,
                    'subject_uuid' => $orderUuid,
                    'subject_type' => static::ORDER_CLASS,
                    'catch_up'     => $catchUp ?: null,
                ], fn ($value) => $value !== null),
            ]
        );
    }

    protected function activeCollection(string $orderUuid): ?Journal
    {
        return Journal::where('type', static::TYPE_COLLECTED)
            ->where('meta->order_uuid', $orderUuid)
            ->latest()
            ->get()
            ->first(fn (Journal $journal) => !data_get($journal->meta, 'reversed_by'));
    }

    /* -- Hand-ins. -------------------------------------------------------------- */

    /**
     * A hand-over was written. Confirmed (as counted, short or over): post it once. Questioned
     * after it was posted: reverse it. Waiting, or questioned before it was posted: nothing.
     */
    public function handoverChanged($handover): void
    {
        $isActive = fn (Journal $journal) => !data_get($journal->meta, 'reversed_by');

        if (in_array($handover->status, static::POSTED_STATUSES, true)) {
            DB::transaction(function () use ($handover, $isActive) {
                // Two saves of the same hand-over at once post it once.
                $this->lockHandover($handover);
                $posted = $this->handinJournals($handover->uuid);
                if ($posted->isEmpty()) {
                    $this->postHandin($handover);
                    $this->recogniseHandin($handover);
                } elseif ($posted->contains($isActive) && $this->recognitionJournals($handover->uuid)->isEmpty()) {
                    // Posted before the cash was recognised on hand-in.
                    $this->recogniseHandin($handover);
                }
            });
        } elseif ($handover->status === 'disputed') {
            DB::transaction(function () use ($handover, $isActive) {
                $this->lockHandover($handover);
                foreach ($this->handinJournals($handover->uuid)->filter($isActive) as $journal) {
                    $this->reverse($journal, static::TYPE_HANDIN_REVERSAL, 'Hand-in questioned - ' . $handover->public_id);
                }
                foreach ($this->recognitionJournals($handover->uuid)->filter($isActive) as $journal) {
                    $this->reverseRecognition($journal, $handover);
                }
            });
        }
    }

    protected function lockHandover($handover): void
    {
        $handoverClass = static::HANDOVER_CLASS;
        $handoverClass::where('uuid', $handover->uuid)->lockForUpdate()->first(['uuid']);
    }

    protected function postHandin($handover): void
    {
        $company  = $handover->company_uuid;
        $driver   = $handover->relationLoaded('driver') ? $handover->driver : $handover->driver()->first();
        $currency = $handover->currency ?: $this->companyCurrency($company);
        $expected = (int) $handover->amount_expected;
        $counted  = $handover->amount_counted !== null ? (int) $handover->amount_counted : $expected;
        $at       = $handover->confirmed_at ?? now();
        $meta     = array_filter([
            'handover_uuid' => $handover->uuid,
            'handover_id'   => $handover->public_id,
            'driver_uuid'   => $handover->driver_uuid,
            'driver_id'     => $driver?->public_id,
            'subject_uuid'  => $handover->uuid,
            'subject_type'  => static::HANDOVER_CLASS,
        ]);
        $name = $driver?->name ?? $driver?->public_id ?? 'a driver';

        // Orders whose cash never reached the books (completed with cash on delivery, never recorded in the app).
        foreach ((array) $handover->orders as $row) {
            $orderUuid = $row['uuid'] ?? null;
            if ($orderUuid && (int) ($row['amount'] ?? 0) > 0 && !$this->activeCollection($orderUuid)) {
                $this->postCollection($company, $orderUuid, $row['id'] ?? null, (int) $row['amount'], $row['currency'] ?? $currency, $handover->driver_uuid, $driver?->public_id, $driver?->name, $row['collected_at'] ?? $at, true);
            }
        }

        $float   = $this->driverFloatAccount($company);
        $transit = $this->inTransitAccount($company);
        $options = fn (string $type) => ['company_uuid' => $company, 'currency' => $currency, 'journal_type' => $type, 'reference' => $handover->public_id, 'entry_date' => $at, 'meta' => $meta];

        $main = min($expected, $counted);
        if ($main > 0) {
            $this->ledgerService->createJournalEntry($transit, $float, $main, "Cash handed in by {$name} - {$handover->public_id}", $options(static::TYPE_HANDIN));
        }
        if ($counted < $expected) {
            $this->ledgerService->createJournalEntry($this->overShortAccount($company), $float, $expected - $counted, "Cash short from {$name} - {$handover->public_id}", $options(static::TYPE_HANDIN_DIFFERENCE));
        } elseif ($counted > $expected) {
            $this->ledgerService->createJournalEntry($transit, $this->overShortAccount($company), $counted - $expected, "Cash over from {$name} - {$handover->public_id}", $options(static::TYPE_HANDIN_DIFFERENCE));
        }
    }

    /**
     * The cash the depot received is no longer owed: settle the invoices waiting for these
     * orders' cash, and recognise the rest as revenue, for the amount actually received.
     */
    protected function recogniseHandin($handover): void
    {
        $company   = $handover->company_uuid;
        $currency  = $handover->currency ?: $this->companyCurrency($company);
        $expected  = (int) $handover->amount_expected;
        $received  = $handover->amount_counted !== null ? (int) $handover->amount_counted : $expected;
        $at        = $handover->confirmed_at ?? now();
        $collected = $this->collectedAccount($company);
        $meta      = array_filter([
            'handover_uuid' => $handover->uuid,
            'handover_id'   => $handover->public_id,
            'driver_uuid'   => $handover->driver_uuid,
        ]);
        $options = fn (string $type) => ['company_uuid' => $company, 'currency' => $currency, 'journal_type' => $type, 'reference' => $handover->public_id, 'entry_date' => $at, 'meta' => array_merge($meta, ['subject_uuid' => $handover->uuid, 'subject_type' => static::HANDOVER_CLASS])];

        // What the depot has of the cash the orders asked for.
        $room    = max(0, min($expected, $received));
        $settled = 0;
        foreach ((array) $handover->orders as $row) {
            $orderUuid = $row['uuid'] ?? null;
            $amount    = min((int) ($row['amount'] ?? 0), $room - $settled);
            if (!$orderUuid || $amount <= 0) {
                continue;
            }
            $invoice = $this->openInvoiceFor($company, $orderUuid, $row['currency'] ?? $currency);
            if (!$invoice) {
                continue;
            }
            $pay = min($amount, (int) $invoice->balance);
            if ($pay <= 0) {
                continue;
            }
            $this->invoiceService->recordPayment($invoice, $pay, [
                'debit_account'  => $collected,
                'payment_method' => 'cash',
                'reference'      => $handover->public_id,
                'entry_date'     => $at,
                'meta'           => array_merge($meta, [
                    'order_uuid'            => $orderUuid,
                    'order_id'              => $row['id'] ?? null,
                    'invoice_uuid'          => $invoice->uuid,
                    'invoice_number'        => $invoice->number,
                    'invoice_status_before' => $invoice->getOriginal('status'),
                    'cash_on_delivery'      => true,
                ]),
            ]);
            $settled += $pay;
        }

        $name    = optional($handover->relationLoaded('driver') ? $handover->driver : $handover->driver()->first())->name ?? 'a driver';
        $revenue = $this->revenueAccount($company);
        $owed    = $room - $settled;
        if ($owed > 0) {
            $this->ledgerService->createJournalEntry($collected, $revenue, $owed, "Cash on delivery revenue from {$name} - {$handover->public_id}", $options(static::TYPE_REVENUE));
        }
        if ($received < $expected) {
            $this->ledgerService->createJournalEntry($collected, $this->overShortAccount($company), $expected - $received, "Cash on delivery not received from {$name} - {$handover->public_id}", $options(static::TYPE_REVENUE_DIFFERENCE));
        } elseif ($received > $expected) {
            $this->ledgerService->createJournalEntry($this->overShortAccount($company), $revenue, $received - $expected, "Cash on delivery received over from {$name} - {$handover->public_id}", $options(static::TYPE_REVENUE_DIFFERENCE));
        }
    }

    /** The order's latest Ledger invoice still waiting for money, in the cash's currency. */
    protected function openInvoiceFor(string $companyUuid, string $orderUuid, ?string $currency): ?Invoice
    {
        return Invoice::where('company_uuid', $companyUuid)
            ->where('order_uuid', $orderUuid)
            ->whereNotIn('status', static::UNPAYABLE_INVOICE_STATUSES)
            ->where('balance', '>', 0)
            ->when($currency, fn ($q) => $q->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', $currency)))
            ->latest()
            ->first();
    }

    /** Every entry that recognised a hand-over's cash (revenue, invoice payments), reversals left out. */
    public function recognitionJournals(string $handoverUuid): Collection
    {
        return Journal::whereIn('type', [static::TYPE_REVENUE, static::TYPE_REVENUE_DIFFERENCE, static::TYPE_INVOICE_PAYMENT])->where('meta->handover_uuid', $handoverUuid)->orderBy('created_at')->get();
    }

    /** Take back a recognition; an invoice it paid owes that amount again. */
    protected function reverseRecognition(Journal $journal, $handover): void
    {
        $this->reverse($journal, static::TYPE_REVENUE_REVERSAL, 'Hand-in questioned - ' . $handover->public_id);
        if ($journal->type !== static::TYPE_INVOICE_PAYMENT) {
            return;
        }

        if ($journal->transaction_uuid) {
            Transaction::where('uuid', $journal->transaction_uuid)->update(['status' => Transaction::STATUS_REVERSED]);
        }
        $invoice = Invoice::where('uuid', data_get($journal->meta, 'invoice_uuid'))->first();
        if ($invoice) {
            $invoice->amount_paid = max(0, (int) $invoice->amount_paid - (int) $journal->amount);
            $invoice->balance     = (int) $invoice->total_amount - (int) $invoice->amount_paid;
            if ($invoice->balance > 0) {
                $invoice->paid_at = null;
                $invoice->status  = $invoice->amount_paid > 0 ? 'partial' : (data_get($journal->meta, 'invoice_status_before') ?: 'sent');
            }
            $invoice->save();
        }
    }

    /** Every entry posted for a hand-over, its reversals left out. */
    public function handinJournals(string $handoverUuid): Collection
    {
        return Journal::whereIn('type', [static::TYPE_HANDIN, static::TYPE_HANDIN_DIFFERENCE])->where('meta->handover_uuid', $handoverUuid)->orderBy('created_at')->get();
    }

    /** The opposite entry, and the original marked as reversed by it. */
    protected function reverse(Journal $journal, string $type, string $description): Journal
    {
        $reversal = $this->ledgerService->createJournalEntry(
            $journal->creditAccount,
            $journal->debitAccount,
            (int) $journal->amount,
            $description,
            [
                'company_uuid' => $journal->company_uuid,
                'currency'     => $journal->currency,
                'journal_type' => $type,
                'reference'    => $journal->reference,
                'entry_date'   => now(),
                'meta'         => array_merge((array) $journal->meta, ['reverses' => $journal->uuid]),
            ]
        );
        $journal->meta = array_merge((array) $journal->meta, ['reversed_by' => $reversal->uuid]);
        $journal->save();

        return $reversal;
    }

    /* -- What drivers hold. ----------------------------------------------------- */

    /**
     * Each driver holding cash: what the app says they collected and haven't handed in, plus
     * what they handed in that the depot hasn't confirmed (it stays on their total until then).
     *
     * @return Collection<int, array>
     */
    public function floats(string $companyUuid): Collection
    {
        $support  = static::SUPPORT_CLASS;
        $handover = static::HANDOVER_CLASS;
        $order    = static::ORDER_CLASS;
        $driver   = static::DRIVER_CLASS;

        $waiting = $handover::where('company_uuid', $companyUuid)->where('status', 'waiting')->get(['driver_uuid', 'amount_expected', 'currency', 'handed_at', 'created_at'])->groupBy('driver_uuid');

        $driverUuids = $order::query()->setEagerLoads([])
            ->where('company_uuid', $companyUuid)
            ->whereNotNull('driver_assigned_uuid')
            ->where('updated_at', '>=', now()->subDays($support::LOOKBACK_DAYS))
            ->where(fn ($q) => $q->where('status', 'completed')->orWhere('meta', 'like', '%cash_collected%'))
            ->distinct()
            ->limit(300)
            ->pluck('driver_assigned_uuid')
            ->merge($waiting->keys())
            ->unique();

        $settings = $this->settings($companyUuid);

        return $driver::whereIn('uuid', $driverUuids)->where('company_uuid', $companyUuid)->get()
            ->map(function ($driver) use ($support, $waiting, $settings) {
                $held        = $support::heldOrders($driver);
                $waitingRows = $waiting->get($driver->uuid, collect());
                if ($held->isEmpty() && $waitingRows->isEmpty()) {
                    return null;
                }
                $currency = $held->pluck('currency')->filter()->first() ?? $waitingRows->pluck('currency')->filter()->first();
                $heldIn   = (int) $held->filter(fn ($row) => !$row['currency'] || !$currency || $row['currency'] === $currency)->sum('amount');
                $waitIn   = (int) $waitingRows->filter(fn ($row) => !$row->currency || !$currency || $row->currency === $currency)->sum('amount_expected');
                $holding  = $heldIn + $waitIn;
                $since    = collect([$held->pluck('collected_at')->filter()->min(), $waitingRows->map(fn ($row) => optional($row->handed_at ?? $row->created_at)->toISOString())->filter()->min()])->filter()->min();

                return [
                    'id'          => $driver->public_id,
                    'uuid'        => $driver->uuid,
                    'name'        => $driver->name,
                    'orders'      => $held->count(),
                    'currency'    => $currency,
                    'holding'     => $holding,
                    'held'        => $heldIn,
                    'waiting'     => $waitIn,
                    'since'       => $since,
                    'limit_state' => $this->limitState($settings, $holding, $currency),
                ];
            })
            ->filter()
            ->sortByDesc('holding')
            ->values();
    }

    /* -- The limit. ------------------------------------------------------------- */

    public function settings(string $companyUuid): array
    {
        $stored = Setting::lookup('company.' . $companyUuid . '.' . static::SETTINGS_KEY, []);

        return $this->normaliseSettings(is_array($stored) ? $stored : []);
    }

    public function saveSettings(string $companyUuid, array $input): array
    {
        $settings = $this->normaliseSettings(array_merge($this->settings($companyUuid), $input));
        Setting::configure('company.' . $companyUuid . '.' . static::SETTINGS_KEY, $settings);
        // Who is over the limit is worked out again against the new one.
        Cache::forget($this->overKey($companyUuid));
        if (static::available()) {
            $this->rememberOver($companyUuid, $this->floats($companyUuid), false);
        }

        return $settings;
    }

    protected function normaliseSettings(array $settings): array
    {
        $settings = array_merge(static::DEFAULT_SETTINGS, array_intersect_key($settings, static::DEFAULT_SETTINGS));
        $limit    = $settings['limit'];
        $settings['limit']              = $limit === null || $limit === '' || (int) $limit <= 0 ? null : (int) $limit;
        $settings['currency']           = $settings['currency'] ? strtoupper((string) $settings['currency']) : null;
        $settings['near_limit_percent'] = max(1, min(100, (int) $settings['near_limit_percent']));
        $settings['tell_dispatch']      = (bool) $settings['tell_dispatch'];
        $settings['stop_cod_offers']    = (bool) $settings['stop_cod_offers'];

        return $settings;
    }

    /** `over`, `near` or null for an amount a driver holds. */
    public function limitState(array $settings, int $holding, ?string $currency): ?string
    {
        $limit = $settings['limit'];
        if (!$limit || ($settings['currency'] && $currency && $settings['currency'] !== $currency)) {
            return null;
        }
        if ($holding > $limit) {
            return 'over';
        }

        return $holding * 100 >= $limit * $settings['near_limit_percent'] ? 'near' : null;
    }

    protected function overKey(string $companyUuid): string
    {
        return 'ledger:driver-cash:over:' . $companyUuid;
    }

    /** Uuids of the company's drivers over the cash limit, as last worked out. */
    public function driversOverLimit(string $companyUuid): array
    {
        return array_keys((array) Cache::get($this->overKey($companyUuid), []));
    }

    /**
     * Work out again whether one driver is over the limit (after they collected or handed in
     * cash), and tell dispatch when they have just gone over.
     */
    public function refreshDriver(string $companyUuid, ?string $driverUuid): void
    {
        if (!$driverUuid || !static::available()) {
            return;
        }
        $settings = $this->settings($companyUuid);
        $over     = (array) Cache::get($this->overKey($companyUuid), []);
        if (!$settings['limit']) {
            if ($over) {
                Cache::forget($this->overKey($companyUuid));
            }

            return;
        }

        $driverClass = static::DRIVER_CLASS;
        $driver      = $driverClass::where('uuid', $driverUuid)->where('company_uuid', $companyUuid)->first();
        if (!$driver) {
            return;
        }
        $support       = static::SUPPORT_CLASS;
        $handoverClass = static::HANDOVER_CLASS;
        $held          = $support::heldOrders($driver);
        $currency      = $settings['currency'] ?? $held->pluck('currency')->filter()->first();
        $holding       = (int) $held->filter(fn ($row) => !$row['currency'] || !$currency || $row['currency'] === $currency)->sum('amount')
            + (int) $handoverClass::where('company_uuid', $companyUuid)->where('driver_uuid', $driverUuid)->where('status', 'waiting')
                ->when($currency, fn ($q) => $q->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', $currency)))->sum('amount_expected');

        $wasOver = isset($over[$driverUuid]);
        if ($this->limitState($settings, $holding, $currency) === 'over') {
            $over[$driverUuid] = $holding;
            if (!$wasOver && $settings['tell_dispatch']) {
                $this->tellDispatch($driver, $holding, $currency, $settings);
            }
        } else {
            unset($over[$driverUuid]);
        }
        Cache::put($this->overKey($companyUuid), $over, now()->addDays(7));
    }

    /** Keep the over-limit list in step with floats just worked out (the page loads do this). */
    public function rememberOver(string $companyUuid, Collection $floats, bool $tell = true): void
    {
        $settings = $this->settings($companyUuid);
        $before   = (array) Cache::get($this->overKey($companyUuid), []);
        $over     = $floats->filter(fn ($row) => $row['limit_state'] === 'over')->mapWithKeys(fn ($row) => [$row['uuid'] => $row['holding']])->all();
        Cache::put($this->overKey($companyUuid), $over, now()->addDays(7));

        if ($tell && $settings['tell_dispatch']) {
            foreach ($floats as $row) {
                if ($row['limit_state'] === 'over' && !isset($before[$row['uuid']])) {
                    $driverClass = static::DRIVER_CLASS;
                    $driver      = $driverClass::where('uuid', $row['uuid'])->first();
                    if ($driver) {
                        $this->tellDispatch($driver, $row['holding'], $row['currency'], $settings);
                    }
                }
            }
        }
    }

    protected function tellDispatch($driver, int $holding, ?string $currency, array $settings): void
    {
        try {
            \Fleetbase\Support\NotificationRegistry::notify(\Fleetbase\Ledger\Notifications\DriverCashLimitReached::class, $driver, [
                'holding'         => $holding,
                'limit'           => $settings['limit'],
                'currency'        => $currency ?? $settings['currency'],
                'stop_cod_offers' => $settings['stop_cod_offers'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('[Ledger] Dispatch could not be told a driver is over the cash limit.', ['driver' => $driver->public_id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Whether an order asks for cash on delivery, so drivers over the limit are not offered it.
     */
    public static function isCashOnDelivery($order): bool
    {
        $payload = $order->relationLoaded('payload') ? $order->payload : $order->payload()->first();
        if (!$payload || (int) $payload->cod_amount <= 0) {
            return false;
        }

        return in_array(strtolower((string) $payload->cod_payment_method), ['', 'cash', 'cod'], true);
    }

    /* -- The Driver cash page. -------------------------------------------------- */

    /**
     * Everything Ledger › Payments › Driver cash shows: the four figures, each driver's float
     * and the hand-ins for the period with the entry each one posted.
     */
    public function summary(string $companyUuid, string $period = 'week'): array
    {
        $settings = $this->settings($companyUuid);
        if (!static::available()) {
            return ['available' => false, 'settings' => $settings, 'figures' => null, 'drivers' => [], 'handins' => []];
        }

        [$from, $to] = $this->periodRange($companyUuid, $period);
        $handoverClass = static::HANDOVER_CLASS;

        $floats = $this->floats($companyUuid);
        $this->rememberOver($companyUuid, $floats);

        $waiting = $handoverClass::where('company_uuid', $companyUuid)->where('status', 'waiting')->with('driver')->latest()->limit(100)->get();
        $inRange = $handoverClass::where('company_uuid', $companyUuid)
            ->where('status', '!=', 'waiting')
            ->where(fn ($q) => $q->whereBetween('confirmed_at', [$from, $to])->orWhere(fn ($q) => $q->whereNull('confirmed_at')->whereBetween('updated_at', [$from, $to])))
            ->with('driver')
            ->latest()
            ->limit(500)
            ->get();

        $settled  = $inRange->whereIn('status', static::POSTED_STATUSES);
        $currency = $floats->pluck('currency')->filter()->first() ?? $inRange->pluck('currency')->filter()->first() ?? $waiting->pluck('currency')->filter()->first() ?? $settings['currency'] ?? $this->companyCurrency($companyUuid);

        $journals = Journal::where('company_uuid', $companyUuid)
            ->whereIn('type', [static::TYPE_HANDIN, static::TYPE_HANDIN_DIFFERENCE])
            ->whereIn('meta->handover_uuid', $waiting->concat($inRange)->pluck('uuid')->all() ?: ['-'])
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (Journal $journal) => data_get($journal->meta, 'handover_uuid'));

        $handins = $waiting->concat($inRange)
            ->sortByDesc(fn ($h) => optional($h->confirmed_at ?? $h->handed_at ?? $h->created_at)->getTimestamp())
            ->values()
            ->map(function ($handover) use ($journals) {
                $entries = $journals->get($handover->uuid, collect());
                $active  = $entries->first(fn (Journal $journal) => !data_get($journal->meta, 'reversed_by'));
                $first   = $active ?? $entries->first();

                return [
                    'id'              => $handover->public_id,
                    'status'          => $handover->status,
                    'method'          => $handover->method,
                    'currency'        => $handover->currency,
                    'amount_expected' => (int) $handover->amount_expected,
                    'amount_counted'  => $handover->amount_counted !== null ? (int) $handover->amount_counted : null,
                    'difference'      => $handover->difference !== null ? (int) $handover->difference : null,
                    'orders'          => count((array) $handover->orders),
                    'driver'          => $handover->driver ? ['id' => $handover->driver->public_id, 'name' => $handover->driver->name] : null,
                    'received_by'     => $handover->received_by_name,
                    'handed_at'       => optional($handover->handed_at ?? $handover->created_at)->toISOString(),
                    'confirmed_at'    => optional($handover->confirmed_at)->toISOString(),
                    'journal'         => $first ? ['id' => $first->public_id, 'number' => $first->number, 'reversed' => !$active] : null,
                ];
            });

        $differences = $settled->whereIn('status', ['short', 'over']);

        // What the period's hand-ins recognised: revenue, and invoices they settled.
        $revenueAccountUuid = Account::where('company_uuid', $companyUuid)->where('code', 'COD-REVENUE')->value('uuid');
        $recognised         = Journal::where('company_uuid', $companyUuid)
            ->whereIn('type', [static::TYPE_REVENUE, static::TYPE_REVENUE_DIFFERENCE, static::TYPE_INVOICE_PAYMENT])
            ->whereIn('meta->handover_uuid', $settled->pluck('uuid')->all() ?: ['-'])
            ->where('currency', $currency)
            ->get()
            ->filter(fn (Journal $journal) => !data_get($journal->meta, 'reversed_by'));

        return [
            'available' => true,
            'period'    => ['name' => $period, 'from' => $from->toISOString(), 'to' => $to->toISOString()],
            'currency'  => $currency,
            'settings'  => $settings,
            'figures'   => [
                'held'        => ['amount' => (int) $floats->where('currency', $currency)->sum('holding'), 'drivers' => $floats->count(), 'orders' => (int) $floats->sum('orders') + $waiting->sum(fn ($h) => count((array) $h->orders))],
                'waiting'     => ['amount' => (int) $waiting->where('currency', $currency)->sum('amount_expected'), 'count' => $waiting->count()],
                'handed_in'   => [
                    'amount'   => (int) $settled->where('currency', $currency)->sum(fn ($h) => (int) ($h->amount_counted ?? $h->amount_expected)),
                    'count'    => $settled->count(),
                    'revenue'  => (int) $recognised->where('credit_account_uuid', $revenueAccountUuid ?? '-')->sum('amount'),
                    'invoiced' => (int) $recognised->where('type', static::TYPE_INVOICE_PAYMENT)->sum('amount'),
                ],
                'differences' => [
                    'amount'     => (int) $differences->where('currency', $currency)->sum('difference'),
                    'short'      => $differences->where('status', 'short')->count(),
                    'over'       => $differences->where('status', 'over')->count(),
                    'questioned' => $inRange->where('status', 'disputed')->count(),
                ],
            ],
            'drivers'   => $floats->map(fn ($row) => collect($row)->except('uuid')->all())->values()->all(),
            'handins'   => $handins->all(),
        ];
    }

    /** The period in the organisation's own time zone. */
    protected function periodRange(string $companyUuid, string $period): array
    {
        $timezone = Company::where('uuid', $companyUuid)->value('timezone');
        try {
            $now = $timezone ? now($timezone) : now();
        } catch (\Throwable) {
            $now = now();
        }

        [$from, $to] = match ($period) {
            'today'     => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'last_week' => [$now->copy()->subWeek()->startOfWeek(), $now->copy()->subWeek()->endOfWeek()],
            'month'     => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
            default     => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
        };

        return [$from->utc(), $to->utc()];
    }

    protected function companyCurrency(string $companyUuid): string
    {
        $accounting = Setting::lookup('company.' . $companyUuid . '.ledger.accounting-settings', []);

        return data_get($accounting, 'base_currency') ?: (Company::where('uuid', $companyUuid)->value('currency') ?: 'USD');
    }
}
