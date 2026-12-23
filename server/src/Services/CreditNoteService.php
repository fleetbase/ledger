<?php

namespace Fleetbase\Ledger\Services;

use Fleetbase\Ledger\DTO\RefundRequest;
use Fleetbase\Ledger\Events\CreditNoteIssued;
use Fleetbase\Ledger\Models\Account;
use Fleetbase\Ledger\Models\CreditApplication;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\CreditNoteItem;
use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceActivity;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Models\Journal;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Support\InvoiceEvents;
use Fleetbase\Ledger\Support\InvoiceRefunds;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Credit notes: what an invoice charged, taken back in whole or in part.
 *
 * Issuing one
 *   - reverses the invoice's revenue for the credited amount (DEBIT the revenue account, CREDIT
 *     accounts receivable: the accounts the invoice's own recognition entry used),
 *   - takes the credited amount off what the invoice still asks for, and
 *   - when the invoice was paid past that, owes the rest back: refunded through the gateway that
 *     took the payment (DEBIT accounts receivable, CREDIT cash, posted by HandleProcessedRefund),
 *     or recorded as a refund made by hand when no gateway took it. A caller may ask for no
 *     refund, and the rest then stays with the company as the customer's credit.
 */
class CreditNoteService
{
    /** Statuses of an invoice nothing can be credited on. */
    private const CLOSED = ['void', 'voided', 'cancelled', 'canceled'];

    public function __construct(protected LedgerService $ledgerService, protected PaymentService $paymentService)
    {
    }

    /**
     * What of an invoice can still be credited, line by line, and where a credit would go.
     *
     * @return array{total: int, credited: int, remaining: int, outstanding: int, refundable: int, currency: ?string, refusal: ?string, lines: array<int, array<string, mixed>>}
     */
    public function creditable(Invoice $invoice): array
    {
        $invoice->loadMissing('items');
        $notes    = CreditNote::with('items')->where('invoice_uuid', $invoice->uuid)->where('status', CreditNote::STATUS_ISSUED)->get();
        $taken    = $notes->flatMap->items->whereNotNull('invoice_item_uuid')->groupBy('invoice_item_uuid');
        $credited = (int) $notes->sum('total_amount');
        $applied  = (int) $notes->sum('applied_amount');
        $owed     = (int) $notes->sum(fn (CreditNote $note) => $this->refundOutstanding($note));

        return [
            'total'       => (int) $invoice->total_amount,
            'credited'    => $credited,
            'remaining'   => max(0, (int) $invoice->total_amount - $credited),
            // what a credit would take off the balance first, and what could go back after that
            'outstanding' => max(0, (int) $invoice->total_amount - (int) $invoice->amount_paid - $applied - CreditApplication::usedOn('invoice_uuid', $invoice->uuid)),
            'refundable'  => max(0, InvoiceRefunds::remaining($invoice) - $owed),
            'currency'    => $invoice->currency,
            'refusal'     => $this->refusal($invoice, $credited),
            'lines'       => $invoice->items->map(function (InvoiceItem $item) use ($taken) {
                $mine = $taken->get($item->uuid, collect());

                return [
                    'uuid'               => $item->uuid,
                    'description'        => $item->description,
                    'quantity'           => (int) $item->quantity,
                    'unit_price'         => (int) $item->unit_price,
                    'amount'             => (int) $item->amount,
                    'tax_rate'           => (float) $item->tax_rate,
                    'tax_amount'         => (int) $item->tax_amount,
                    'credited_quantity'  => (int) $mine->sum('quantity'),
                    'remaining_quantity' => max(0, (int) $item->quantity - (int) $mine->sum('quantity')),
                    'remaining_amount'   => max(0, (int) $item->amount - (int) $mine->sum('amount')),
                    'remaining_tax'      => max(0, (int) $item->tax_amount - (int) $mine->sum('tax_amount')),
                ];
            })->values()->all(),
        ];
    }

    /** Why nothing can be credited on an invoice, or null. */
    public function refusal(Invoice $invoice, ?int $credited = null): ?string
    {
        if (in_array($invoice->status, self::CLOSED, true)) {
            return "Invoice {$invoice->number} is void, so there is nothing to credit.";
        }
        $credited ??= (int) CreditNote::where('invoice_uuid', $invoice->uuid)->where('status', CreditNote::STATUS_ISSUED)->sum('total_amount');
        if ((int) $invoice->total_amount - $credited <= 0) {
            return "Invoice {$invoice->number} is credited in full already.";
        }

        return null;
    }

    /**
     * Issue a credit note against an invoice.
     *
     * `$data`:
     *   - `lines` (required): each either `invoice_item_uuid` + `quantity` (the line's own price and
     *     tax, in proportion), or a line with its own `description` and `amount` (and `quantity`,
     *     `unit_price`, `tax_rate`, `tax_amount`); an `amount` below zero keeps something back (a fee).
     *     A line may give both, to credit units of an invoice line at another amount.
     *   - `reason`, `notes`, `date`, `meta`
     *   - `refund` (default true): give back what was paid past the invoice's balance. False keeps
     *     it as the customer's credit.
     *   - `number`: a number to use when nobody has it yet (else the next `CN-` number).
     *   - `source_key`: what it is issued for elsewhere; a second call with the same key returns the
     *     note the first one made.
     *
     * @throws \InvalidArgumentException with a sentence saying what to do
     */
    public function issue(Invoice $invoice, array $data): CreditNote
    {
        $key = trim((string) ($data['source_key'] ?? '')) ?: null;
        if ($key && ($made = CreditNote::withTrashed()->where('source_key', $key)->first())) {
            return $made->load('items');
        }

        $note = DB::transaction(function () use ($invoice, $data, $key) {
            $invoice = Invoice::withoutEagerLoads()->with('items')->where('uuid', $invoice->uuid)->lockForUpdate()->firstOrFail();
            $before  = $this->creditable($invoice);
            if ($before['refusal']) {
                throw new \InvalidArgumentException($before['refusal']);
            }

            $lines = $this->lines($invoice, (array) ($data['lines'] ?? []), collect($before['lines'])->keyBy('uuid'));
            $net   = (int) $lines->sum('amount');
            $tax   = (int) $lines->sum('tax_amount');
            $total = $net + $tax;
            if ($total <= 0) {
                throw new \InvalidArgumentException('A credit note has to credit something. Say how many of which line.');
            }
            if ($total > $before['remaining']) {
                throw new \InvalidArgumentException("Only {$before['remaining']} of invoice {$invoice->number} is left to credit, in its smallest currency unit, and this would credit {$total}.");
            }

            $applied = min($total, $before['outstanding']);
            $refund  = ($data['refund'] ?? true) ? min($total - $applied, $before['refundable']) : 0;
            $number  = trim((string) ($data['number'] ?? '')) ?: null;

            $note = CreditNote::create([
                'company_uuid'    => $invoice->company_uuid,
                'created_by_uuid' => session('user'),
                'invoice_uuid'    => $invoice->uuid,
                'customer_uuid'   => $invoice->customer_uuid,
                'customer_type'   => $invoice->customer_type,
                'number'          => $number && !CreditNote::withTrashed()->where('number', $number)->exists() ? $number : null,
                'date'            => $data['date'] ?? now(),
                'currency'        => $invoice->currency,
                'subtotal'        => $net,
                'tax'             => $tax,
                'total_amount'    => $total,
                'applied_amount'  => $applied,
                'refund_amount'   => $refund,
                'refunded_amount' => 0,
                'refund_status'   => $refund > 0 ? CreditNote::REFUND_PENDING : null,
                'reason'          => trim((string) ($data['reason'] ?? '')) ?: null,
                'notes'           => trim((string) ($data['notes'] ?? '')) ?: null,
                'source_key'      => $key,
                'meta'            => (array) ($data['meta'] ?? []),
            ]);
            foreach ($lines as $line) {
                CreditNoteItem::create(['credit_note_uuid' => $note->uuid] + $line);
            }

            $journal = $this->reverseRevenue($invoice, $note);
            $note->update(['meta' => array_merge((array) $note->meta, ['journal_uuid' => $journal?->uuid, 'revenue_reversed' => $journal !== null])]);

            $this->settle($invoice, $before['credited'] + $total);

            event(new CreditNoteIssued($note, $invoice));

            return $note;
        });

        if ($note->refundDue() > 0) {
            $note = $this->refund($note);
        }

        return $note->fresh('items') ?? $note;
    }

    /**
     * Pay back what a credit note owes: through the gateway payments on its invoice, newest first,
     * and by hand for whatever no gateway took. Safe to call again after a gateway refused.
     */
    public function refund(CreditNote $note): CreditNote
    {
        $due = $this->refundOutstanding($note);
        if ($due <= 0) {
            return $note;
        }

        $invoice  = Invoice::withoutEagerLoads()->where('uuid', $note->invoice_uuid)->firstOrFail();
        $attempts = [];
        $isFailed = false;

        // every payment listed has something left to give back, and the loop stops once nothing is due
        foreach (InvoiceRefunds::refundable($invoice) as $payment) {
            $amount  = min($due, (int) $payment['refundable_amount']);
            $attempt = ['gateway' => data_get($payment, 'gateway.name'), 'driver' => data_get($payment, 'gateway.driver'), 'payment' => $payment['gateway_transaction_id'], 'amount' => $amount, 'at' => now()->toIso8601String()];
            try {
                $response = $this->paymentService->refund((string) data_get($payment, 'gateway.uuid'), new RefundRequest(
                    gatewayTransactionId: (string) $payment['gateway_transaction_id'],
                    amount: $amount,
                    currency: (string) ($invoice->currency ?? data_get($payment, 'currency')),
                    reason: $note->reason,
                    invoiceUuid: $invoice->uuid,
                    metadata: [
                        'refund_kind'        => $amount >= InvoiceRefunds::remaining($invoice) ? 'full' : 'partial',
                        'invoice_uuid'       => $invoice->uuid,
                        'invoice_public_id'  => $invoice->public_id,
                        'credit_note_uuid'   => $note->uuid,
                        'credit_note_number' => $note->number,
                    ],
                ));
                $attempt += ['status' => $response->status, 'ok' => $response->isSuccessful(), 'message' => $response->message, 'reference' => $response->gatewayTransactionId, 'refund_url' => data_get($response->data, 'refund_url') ?? data_get($response->data, 'taler_refund_uri')];
            } catch (\Throwable $failed) {
                Log::channel('ledger')->error('[Ledger] Credit note refund failed at the gateway.', ['credit_note_uuid' => $note->uuid, 'error' => $failed->getMessage()]);
                $attempt += ['status' => 'failed', 'ok' => false, 'message' => $failed->getMessage()];
            }
            $attempts[] = $attempt;
            if ($attempt['ok']) {
                $due -= $amount;
            } else {
                $isFailed = true;
            }
            if ($due <= 0) {
                break;
            }
        }

        // What no gateway took was paid by hand, and goes back by hand.
        $byHand = !$isFailed && $due > 0 ? $this->refundByHand($note, $invoice, $due) : 0;

        // A listener may have written to the note meanwhile (it posts gateway refunds).
        $note                = CreditNote::where('uuid', $note->uuid)->firstOrFail();
        $note->meta          = array_merge((array) $note->meta, ['refunds' => array_merge((array) data_get($note->meta, 'refunds', []), $attempts)]);
        $note->refund_status = match (true) {
            $note->refundDue() <= 0 => CreditNote::REFUND_REFUNDED,
            $isFailed               => CreditNote::REFUND_FAILED,
            default                 => CreditNote::REFUND_PENDING,
        };
        $viaGateway = (bool) array_filter($attempts, fn ($one) => $one['ok']);
        if ($byHand > 0) {
            $note->refund_method = $viaGateway || in_array($note->refund_method, ['gateway', 'mixed'], true) ? 'mixed' : 'manual';
        } elseif ($viaGateway) {
            $note->refund_method = in_array($note->refund_method, ['manual', 'mixed'], true) ? 'mixed' : 'gateway';
        }
        $note->save();

        return $note;
    }

    /**
     * What a credit note still has to give back that is not on its way already: a gateway refund is
     * posted by a queued listener, so what was sent counts before the note says so.
     */
    public function refundOutstanding(CreditNote $note): int
    {
        $sent = (int) GatewayTransaction::where('company_uuid', $note->company_uuid)->where('type', 'refund')->whereNotIn('status', ['failed'])->where('raw_response->credit_note_uuid', $note->uuid)->sum('amount');
        $sent += (int) data_get($note->meta, 'refunded_by_hand', 0);

        return max(0, (int) $note->refund_amount - max((int) $note->refunded_amount, $sent));
    }

    /**
     * Credit notes this invoice's customer kept something of, oldest first, in its currency.
     *
     * @return Collection<int, CreditNote>
     */
    protected function kept(Invoice $invoice): Collection
    {
        if (!$invoice->customer_uuid || !CreditNote::ready() || !CreditApplication::ready()) {
            return collect();
        }

        return CreditNote::where('company_uuid', $invoice->company_uuid)
            ->where('customer_uuid', $invoice->customer_uuid)
            ->where('currency', $invoice->currency)
            ->where('status', CreditNote::STATUS_ISSUED)
            ->whereRaw('total_amount - applied_amount - refund_amount > 0')
            ->orderBy('id')
            ->get()
            ->filter(fn (CreditNote $note) => $note->unapplied() > 0)
            ->values();
    }

    /** What credit this invoice's customer kept, and how much of it the invoice can use. */
    public function keptFor(Invoice $invoice): array
    {
        $kept = (int) $this->kept($invoice)->sum(fn (CreditNote $note) => $note->unapplied());

        return [
            'available' => $kept,
            'usable'    => in_array($invoice->status, Invoice::OPEN_STATUSES, true) ? min($kept, max(0, (int) $invoice->balance)) : 0,
            'used'      => CreditApplication::usedOn('invoice_uuid', $invoice->uuid),
            'currency'  => $invoice->currency,
        ];
    }

    /**
     * Pay an invoice, or part of it, with credit its customer kept: the oldest first. The books
     * need no entry: both sides are the same customer's receivable.
     *
     * @throws \InvalidArgumentException when there is nothing to use or it is not out
     */
    public function useKept(Invoice $invoice, ?int $amount = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $amount) {
            $invoice = Invoice::withoutEagerLoads()->where('uuid', $invoice->uuid)->lockForUpdate()->firstOrFail();
            if (!in_array($invoice->status, Invoice::OPEN_STATUSES, true)) {
                throw new \InvalidArgumentException("Invoice {$invoice->number} is not waiting for a payment.");
            }
            // Two invoices reaching for the same credit: the second waits, then sees what is left.
            CreditNote::where('company_uuid', $invoice->company_uuid)->where('customer_uuid', $invoice->customer_uuid)->lockForUpdate()->pluck('uuid');
            $notes = $this->kept($invoice);
            $left  = min((int) $notes->sum(fn (CreditNote $note) => $note->unapplied()), (int) $invoice->balance, $amount ?? PHP_INT_MAX);
            if ($left <= 0) {
                throw new \InvalidArgumentException('This customer has no credit left to use.');
            }

            foreach ($notes as $note) {
                $part = min($left, $note->unapplied());
                CreditApplication::create(['company_uuid' => $invoice->company_uuid, 'credit_note_uuid' => $note->uuid, 'invoice_uuid' => $invoice->uuid, 'created_by_uuid' => session('user'), 'amount' => $part]);
                InvoiceActivity::note($invoice, InvoiceActivity::CREDIT_USED, ['amount' => $part, 'number' => $note->number], session('user'));
                $left -= $part;
                if ($left <= 0) {
                    break;
                }
            }

            $invoice->balance = max(0, (int) $invoice->total_amount - (int) $invoice->amount_paid - $invoice->creditApplied());
            if ((int) $invoice->balance === 0) {
                // The credit was money the customer paid before, so this is paid
                $invoice->status  = 'paid';
                $invoice->paid_at = now();
            }
            $invoice->save();

            return $invoice;
        });
    }

    /** A credit note as the console reads it. */
    public function show(CreditNote $note): array
    {
        $note->loadMissing(['items', 'invoice' => fn ($query) => $query->withoutEagerLoads()]);

        return [
            'id'               => $note->public_id,
            'uuid'             => $note->uuid,
            'number'           => $note->number,
            'status'           => $note->status,
            'date'             => $note->date?->toDateString(),
            'currency'         => $note->currency,
            'subtotal'         => (int) $note->subtotal,
            'tax'              => (int) $note->tax,
            'total_amount'     => (int) $note->total_amount,
            'applied_amount'   => (int) $note->applied_amount,
            'refund_amount'    => (int) $note->refund_amount,
            'refunded_amount'  => (int) $note->refunded_amount,
            'unapplied_amount' => $note->unapplied(),
            'refund_status'    => $note->refund_status,
            'refund_method'    => $note->refund_method,
            'reason'           => $note->reason,
            'notes'            => $note->notes,
            'source'           => data_get($note->meta, 'source'),
            'refunds'          => array_values((array) data_get($note->meta, 'refunds', [])),
            'is_posted'        => (bool) data_get($note->meta, 'revenue_reversed', false),
            'invoice'          => $note->invoice ? ['id' => $note->invoice->public_id, 'uuid' => $note->invoice->uuid, 'number' => $note->invoice->number] : null,
            'items'            => $note->items->map(fn (CreditNoteItem $item) => [
                'uuid'   => $item->uuid, 'invoice_item_uuid' => $item->invoice_item_uuid, 'description' => $item->description, 'quantity' => (int) $item->quantity, 'unit_price' => (int) $item->unit_price,
                'amount' => (int) $item->amount, 'tax_rate' => (float) $item->tax_rate, 'tax_amount' => (int) $item->tax_amount,
            ])->values()->all(),
            'created_at'       => $note->created_at?->toIso8601String(),
        ];
    }

    /**
     * The lines of a credit note from what was asked for.
     *
     * @param Collection<string, array<string, mixed>> $left what is left of each invoice line, by its uuid
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function lines(Invoice $invoice, array $asked, Collection $left): Collection
    {
        $taking = [];

        return collect($asked)->map(function ($line) use ($invoice, $left, &$taking) {
            $uuid     = data_get($line, 'invoice_item_uuid') ?: null;
            $of       = $uuid ? $left->get($uuid) : null;
            $isOwn    = is_numeric(data_get($line, 'amount'));
            // a value given as null is one not given (the endpoint lets a line leave any of them out)
            $quantity = (int) (data_get($line, 'quantity') ?? ($isOwn && !$of ? 1 : 0));
            if ($uuid && !$of) {
                throw new \InvalidArgumentException("A line to credit is not on invoice {$invoice->number}.");
            }
            if (!$of && !$isOwn) {
                throw new \InvalidArgumentException('A credit note line needs an invoice line or an amount of its own.');
            }
            if ($quantity < 1 && !$isOwn) {
                return null;
            }
            if ($of) {
                $can = $of['remaining_quantity'] - ($taking[$uuid] ?? 0);
                if ($quantity > $can) {
                    throw new \InvalidArgumentException("{$of['description']}: only {$can} can still be credited.");
                }
                $taking[$uuid] = ($taking[$uuid] ?? 0) + $quantity;
            }
            if ($isOwn) {
                $amount = (int) round((float) $line['amount']);
                $rate   = (float) (data_get($line, 'tax_rate') ?? $of['tax_rate'] ?? 0);
                $tax    = is_numeric(data_get($line, 'tax_amount')) ? (int) round((float) $line['tax_amount']) : (int) round($amount * $rate / 100);
            } else {
                // the last units of a line take what is left of it, so the parts add up to the whole
                $isRest = $quantity === $of['remaining_quantity'];
                $share  = $quantity / max(1, $of['quantity']);
                $amount = $isRest ? $of['remaining_amount'] : (int) round($of['amount'] * $share);
                $tax    = $isRest ? $of['remaining_tax'] : (int) round($of['tax_amount'] * $share);
                $rate   = $of['tax_rate'];
            }

            return [
                'invoice_item_uuid' => $uuid,
                'description'       => trim((string) data_get($line, 'description')) ?: ($of['description'] ?? 'Credit'),
                'quantity'          => $quantity,
                'unit_price'        => (int) round((float) (data_get($line, 'unit_price') ?? $of['unit_price'] ?? $amount)),
                'amount'            => $amount,
                'tax_rate'          => $rate,
                'tax_amount'        => $tax,
                'meta'              => (array) data_get($line, 'meta', []),
            ];
        })->filter()->values();
    }

    /**
     * Take the credited amount out of revenue again, through the accounts the invoice's own
     * recognition entry used. An invoice whose revenue was never recognised has nothing to reverse.
     */
    protected function reverseRevenue(Invoice $invoice, CreditNote $note): ?Journal
    {
        $recognised = Journal::with(['debitAccount', 'creditAccount'])->where('type', 'revenue_recognition')->where('status', 'posted')->where('meta->invoice_uuid', $invoice->uuid)->orderBy('created_at')->first();
        if (!$recognised || !$recognised->debitAccount || !$recognised->creditAccount) {
            Log::channel('ledger')->info('[Ledger] Credit note issued for an invoice with no recognised revenue; no journal entry posted.', ['credit_note_uuid' => $note->uuid, 'invoice_uuid' => $invoice->uuid]);

            return null;
        }

        return $this->ledgerService->createJournalEntry(
            $recognised->creditAccount,
            $recognised->debitAccount,
            (int) $note->total_amount,
            "Credit note {$note->number} for invoice {$invoice->number}",
            [
                'company_uuid' => $invoice->company_uuid,
                'currency'     => $invoice->currency,
                'journal_type' => 'credit_note',
                'reference'    => $note->number,
                'entry_date'   => $note->date ?? now(),
                'meta'         => [
                    'invoice_uuid'          => $invoice->uuid,
                    'credit_note_uuid'      => $note->uuid,
                    'reverses_journal_uuid' => $recognised->uuid,
                    'subject_uuid'          => $note->uuid,
                    'subject_type'          => CreditNote::class,
                ],
            ]
        );
    }

    /** The invoice after a credit note: what it still asks for, and whether that settles it. */
    protected function settle(Invoice $invoice, int $credited): void
    {
        $previous         = (string) $invoice->status;
        $invoice->balance = max(0, (int) $invoice->total_amount - (int) $invoice->amount_paid - $invoice->creditApplied());
        $invoice->meta    = array_merge((array) $invoice->meta, ['credited_amount' => $credited]);

        if ((int) $invoice->balance === 0 && in_array($previous, ['draft', 'sent', 'viewed', 'partial', 'overdue'], true)) {
            // what was left is credited: paid when money came in for the rest, else nothing is owed
            $invoice->status = (int) $invoice->amount_paid > 0 ? 'paid' : 'credited';
            if ($invoice->status === 'paid' && !$invoice->paid_at) {
                $invoice->paid_at = now();
            }
        }
        // Saving through the model lets InvoiceObserver announce a status that changed.
        $invoice->save();
    }

    /** Money given back outside a gateway: the transaction, its journal entry and the invoice's tally. */
    protected function refundByHand(CreditNote $note, Invoice $invoice, int $amount): int
    {
        return DB::transaction(function () use ($note, $invoice, $amount) {
            $note    = CreditNote::where('uuid', $note->uuid)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::withoutEagerLoads()->where('uuid', $invoice->uuid)->lockForUpdate()->firstOrFail();
            $amount  = min($amount, $note->refundDue(), InvoiceRefunds::remaining($invoice));
            if ($amount <= 0) {
                return 0;
            }

            $transaction = Transaction::create([
                'company_uuid'      => $invoice->company_uuid,
                'owner_uuid'        => $invoice->customer_uuid,
                'owner_type'        => $invoice->customer_type,
                'customer_uuid'     => $invoice->customer_uuid,
                'customer_type'     => $invoice->customer_type,
                'payer_uuid'        => $invoice->company_uuid,
                'payer_type'        => \Fleetbase\Models\Company::class,
                'payee_uuid'        => $invoice->customer_uuid,
                'payee_type'        => $invoice->customer_type,
                'amount'            => $amount,
                'net_amount'        => $amount,
                'currency'          => $invoice->currency,
                'description'       => "Refund of credit note {$note->number}",
                'type'              => 'credit_note_refund',
                'direction'         => 'debit',
                'status'            => Transaction::STATUS_SUCCESS,
                'settlement_status' => Transaction::SETTLEMENT_STATUS_REFUNDED,
                'payment_method'    => 'manual',
                'reference'         => $note->number,
                'settled_at'        => now(),
                'settled_amount'    => $amount,
                'settled_currency'  => $invoice->currency,
                'subject_uuid'      => $invoice->uuid,
                'subject_type'      => Invoice::class,
                'context_uuid'      => $invoice->uuid,
                'context_type'      => Invoice::class,
                'meta'              => ['origin' => 'credit-note', 'credit_note_uuid' => $note->uuid],
            ]);

            $this->ledgerService->createJournalEntry(
                $this->account($invoice->company_uuid, 'AR-DEFAULT', 'Accounts Receivable', Account::TYPE_ASSET, 'Default accounts receivable account'),
                $this->account($invoice->company_uuid, 'CASH-DEFAULT', 'Cash', Account::TYPE_ASSET, 'Default cash account'),
                $amount,
                "Refund of credit note {$note->number}",
                [
                    'company_uuid'     => $invoice->company_uuid,
                    'currency'         => $invoice->currency,
                    'journal_type'     => 'credit_note_refund',
                    'reference'        => $note->number,
                    'transaction_uuid' => $transaction->uuid,
                    'meta'             => ['invoice_uuid' => $invoice->uuid, 'credit_note_uuid' => $note->uuid, 'subject_uuid' => $note->uuid, 'subject_type' => CreditNote::class],
                ]
            );

            $note->refunded_amount = (int) $note->refunded_amount + $amount;
            $note->meta            = array_merge((array) $note->meta, ['refunded_by_hand' => (int) data_get($note->meta, 'refunded_by_hand', 0) + $amount]);
            $note->save();

            $previous        = (string) $invoice->status;
            $refunded        = min((int) $invoice->total_amount, InvoiceRefunds::refunded($invoice) + $amount);
            $invoice->meta   = array_merge((array) $invoice->meta, ['refunded_amount' => $refunded]);
            $invoice->status = $refunded >= (int) $invoice->total_amount ? 'refunded' : $previous;
            $invoice->saveQuietly();
            InvoiceEvents::statusChanged($invoice, $previous, 'credit_note_refund');

            return $amount;
        });
    }

    protected function account(string $companyUuid, string $code, string $name, string $type, string $description): Account
    {
        return Account::updateOrCreate(['company_uuid' => $companyUuid, 'code' => $code], ['name' => $name, 'type' => $type, 'description' => $description, 'is_system_account' => true, 'status' => 'active']);
    }
}
