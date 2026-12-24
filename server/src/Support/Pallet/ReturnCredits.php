<?php

namespace Fleetbase\Ledger\Support\Pallet;

use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Services\CreditNoteService;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\SalesReturnLine;
use Fleetbase\Pallet\Support\PurchaseDocument;
use Fleetbase\Pallet\Support\SalesReturns;
use Illuminate\Support\Facades\Log;

/**
 * Credit notes for Pallet returns.
 *
 * When Pallet credits a return (goods are back, inspected, and somebody settled it as a credit note
 * or a refund), Ledger issues a credit note against the invoice that billed those units: the goods at
 * the price they were invoiced at, less the restocking fee Pallet kept, with tax, to the same total
 * Pallet worked out. Units billed on several invoices are credited oldest invoice first, one credit
 * note each. Settled as a refund, what the customer paid past the invoice's balance goes back (through
 * the gateway that took it, else recorded by hand); settled as a credit note, it stays as their credit.
 * A return settled by replacement is no credit at all.
 */
class ReturnCredits
{
    public const SOURCE = 'pallet:sales-return';

    /**
     * Pallet asks what crediting a return writes in the books (a preview) or has it written.
     *
     * @return array<int, array{name: string, text: string, url: ?string}>
     */
    public static function credits(SalesReturn $return, bool $isPreview = true): array
    {
        $order = SalesOrder::where('uuid', $return->sales_order_uuid)->first();
        if (!$order) {
            return [];
        }
        $invoices = OrderInvoices::of($order, false);
        if ($invoices->isEmpty()) {
            // an order another system sold and billed is none of Ledger's
            return OrderInvoices::isOwnChannel($order) ? [['name' => 'Ledger', 'text' => 'This order has no invoice in Ledger, so no credit note is written', 'url' => null]] : [];
        }

        $at     = $isPreview ? null : count((array) data_get($return->meta, 'credits', [])) - 1;
        $credit = $isPreview ? SalesReturns::figures($return) + ['how' => $return->settle_as] : data_get($return->meta, "credits.{$at}");
        if (!$credit || data_get($credit, 'how') === 'replace' || (int) data_get($credit, 'total', 0) < 1) {
            return [];
        }
        $plans = static::plan($return, (array) $credit, $invoices);
        $money = fn (int $amount) => PurchaseDocument::money($amount, $order->currency);
        $wrote = [];

        foreach ($plans['notes'] as $nth => $plan) {
            /** @var Invoice $invoice */
            $invoice = $plan['invoice'];
            if ($isPreview) {
                $wrote[] = ['name' => 'Ledger', 'text' => 'Credit note for ' . $money($plan['total']) . " against invoice {$invoice->number}", 'url' => null];
                continue;
            }
            try {
                $note = app(CreditNoteService::class)->issue($invoice, [
                    'lines'      => $plan['lines'],
                    'reason'     => "Return {$return->number}",
                    'refund'     => data_get($credit, 'how') === 'refund',
                    'number'     => $nth === 0 ? data_get($credit, 'number') : null,
                    'source_key' => implode(':', [static::SOURCE, $return->uuid, $at, $invoice->uuid]),
                    'meta'       => ['source' => ['type' => static::SOURCE, 'uuid' => $return->uuid, 'number' => $return->number, 'sales_order_uuid' => $order->uuid, 'order_number' => $order->order_number ?: $order->public_id, 'settled_as' => data_get($credit, 'how')]],
                ]);
                $wrote[] = ['name' => "Credit note {$note->number}", 'text' => static::sentence($note, $invoice, $money), 'url' => null];
            } catch (\Throwable $failed) {
                Log::channel('ledger')->error('[Ledger] No credit note for a Pallet return.', ['return_uuid' => $return->uuid, 'invoice_uuid' => $invoice->uuid, 'error' => $failed->getMessage()]);
                $wrote[] = ['name' => 'Ledger', 'text' => "No credit note was written against {$invoice->number}: " . ($failed instanceof \InvalidArgumentException ? $failed->getMessage() : 'something went wrong. Issue it on the invoice in Ledger'), 'url' => null];
            }
        }
        if ($plans['loose'] > 0) {
            $wrote[] = ['name' => 'Ledger', 'text' => "{$plans['loose']} returned " . ($plans['loose'] === 1 ? 'unit was' : 'units were') . ' never invoiced or credited already, so ' . ($isPreview ? 'no credit note covers them' : 'no credit note was written for them'), 'url' => null];
        }

        return $wrote;
    }

    /**
     * Which invoice gets what: the credited units of each return line go to the invoice lines that
     * billed that order line, oldest invoice first, as far as they are not credited yet.
     *
     * @return array{notes: array<int, array{invoice: Invoice, lines: array, total: int}>, loose: int}
     */
    public static function plan(SalesReturn $return, array $credit, $invoices): array
    {
        $service = app(CreditNoteService::class);
        $lines   = SalesReturnLine::with('item')->whereIn('uuid', collect($credit['lines'] ?? [])->pluck('uuid'))->get()->keyBy('uuid');
        $open    = [];
        foreach ($invoices as $invoice) {
            $can = $service->creditable($invoice);
            if ($can['refusal']) {
                continue;
            }
            $for                  = InvoiceItem::where('invoice_uuid', $invoice->uuid)->get()->mapWithKeys(fn ($item) => [$item->uuid => data_get($item->meta, 'sales_order_item_uuid')]);
            $open[$invoice->uuid] = ['invoice' => $invoice, 'remaining' => $can['remaining'], 'lines' => array_map(fn ($line) => $line + ['for' => $for[$line['uuid']] ?? null], $can['lines'])];
        }

        $notes = [];
        $loose = 0;
        foreach ((array) ($credit['lines'] ?? []) as $one) {
            $line  = $lines->get($one['uuid']);
            $units = (int) $one['units'];
            if (!empty($one['is_extra']) || $one['value'] === null || !$line?->sales_order_item_uuid || $units < 1) {
                continue;
            }
            $rate = (float) $line->item?->tax_rate;
            $left = $units;
            $gone = ['value' => 0, 'fee' => 0];
            foreach ($open as $uuid => &$invoice) {
                foreach ($invoice['lines'] as &$billed) {
                    $take = $billed['for'] === $line->sales_order_item_uuid ? min($left, (int) $billed['remaining_quantity']) : 0;
                    if ($take < 1) {
                        continue;
                    }
                    $left -= $take;
                    $billed['remaining_quantity'] -= $take;
                    // the last units take what is left of the line's value and fee, so the parts add up
                    $value = $left === 0 ? (int) $one['value'] - $gone['value'] : (int) round($one['value'] * $take / $units);
                    $fee   = $left === 0 ? (int) $one['fee'] - $gone['fee'] : (int) round($one['fee'] * $take / $units);
                    $gone['value'] += $value;
                    $gone['fee'] += $fee;
                    $notes[$uuid] ??= ['invoice' => $invoice['invoice'], 'lines' => [], 'fee' => 0, 'fee_tax' => 0, 'remaining' => $invoice['remaining']];
                    $notes[$uuid]['lines'][] = ['invoice_item_uuid' => $billed['uuid'], 'quantity' => $take, 'amount' => $value, 'tax_rate' => $rate, 'tax_amount' => (int) round($value * $rate / 100), 'meta' => ['sales_return_line_uuid' => $line->uuid]];
                    $notes[$uuid]['fee'] += $fee;
                    $notes[$uuid]['fee_tax'] += (int) round($fee * $rate / 100);
                }
                unset($billed);
                if ($left < 1) {
                    break;
                }
            }
            unset($invoice);
            $loose += $left;
        }

        foreach ($notes as &$note) {
            if ($note['fee'] > 0) {
                $note['lines'][] = ['description' => 'Restocking fee', 'quantity' => 1, 'unit_price' => -$note['fee'], 'amount' => -$note['fee'], 'tax_rate' => 0, 'tax_amount' => -$note['fee_tax'], 'meta' => ['kind' => 'restocking-fee']];
            }
            $note['total'] = (int) array_sum(array_column($note['lines'], 'amount')) + (int) array_sum(array_column($note['lines'], 'tax_amount'));
        }
        unset($note);
        $notes = array_values($notes);

        // Pallet's total is the one the customer was told: a cent of rounding goes on the last note's tax.
        if ($notes && $loose === 0) {
            $off = (int) ($credit['total'] ?? 0) - (int) array_sum(array_column($notes, 'total'));
            if ($off !== 0 && abs($off) <= count($credit['lines'] ?? []) + 1) {
                $last = count($notes) - 1;
                $notes[$last]['lines'][0]['tax_amount'] += $off;
                $notes[$last]['total'] += $off;
            }
        }
        // never more than the invoice has left to credit
        foreach ($notes as &$note) {
            $over = $note['total'] - $note['remaining'];
            if ($over > 0) {
                $first = &$note['lines'][0];
                $tax   = min($over, max(0, $first['tax_amount']));
                $first['tax_amount'] -= $tax;
                $first['amount'] -= $over - $tax;
                $note['total'] -= $over;
                unset($first);
            }
        }
        unset($note);

        return ['notes' => array_values(array_filter($notes, fn ($note) => $note['total'] > 0)), 'loose' => $loose];
    }

    /** What a credit note did, in a sentence for the return's card. */
    public static function sentence(CreditNote $note, Invoice $invoice, \Closure $money): string
    {
        $parts = [];
        if ($note->applied_amount > 0) {
            $parts[] = $money((int) $note->applied_amount) . " off invoice {$invoice->number}";
        }
        if ($note->refund_amount > 0) {
            $parts[] = match ($note->refund_status) {
                CreditNote::REFUND_REFUNDED => $money((int) $note->refund_amount) . ' refunded' . ($note->refund_method === 'manual' ? ' (recorded, pay it back by hand)' : ''),
                CreditNote::REFUND_FAILED   => $money((int) $note->refund_amount) . ' to refund, which the payment gateway refused. Try again on the invoice in Ledger',
                default                     => $money((int) $note->refund_amount) . ' being refunded',
            };
        }
        if ($note->unapplied() > 0) {
            $parts[] = $money($note->unapplied()) . ' kept as credit for the customer';
        }

        return $money((int) $note->total_amount) . " against invoice {$invoice->number}" . ($parts ? ': ' . implode(', ', $parts) : '');
    }
}
