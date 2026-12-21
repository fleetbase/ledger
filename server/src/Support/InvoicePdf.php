<?php

namespace Fleetbase\Ledger\Support;

use Fleetbase\FleetOps\Support\LabelPdf;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Models\Company;
use Fleetbase\Models\Template;
use Fleetbase\Services\TemplateRenderService;
use Fleetbase\Support\Utils;

/**
 * An invoice as a PDF: with its template when it has one, else on the plain page its customer sees.
 */
class InvoicePdf
{
    public static function make(Invoice $invoice)
    {
        if ($invoice->template) {
            $template = static::normaliseTemplate($invoice->template);

            $html     = app(TemplateRenderService::class)->renderToHtml($template, $invoice);

            // The template draws its own margins inside the page
            return static::write(str_replace('<style>', '<style>@page { margin: 0; }', $html), static::paper($template));
        }

        return static::write(view('ledger::pdf.invoice', static::page($invoice))->render(), 'a4');
    }

    /**
     * Written the way Fleet-Ops writes its labels: core-api's own PDF writer needs a browser on
     * the server, which a normal install does not have.
     *
     * @return \Barryvdh\DomPDF\PDF
     */
    protected static function write(string $html, string|array $paper)
    {
        return LabelPdf::fromHtml($html)->setPaper($paper);
    }

    /** A template's page in points, the unit the writer counts in. */
    public static function paper(Template $template): string|array
    {
        $points = ['mm' => 72 / 25.4, 'cm' => 72 / 2.54, 'in' => 72, 'px' => 0.75][$template->unit] ?? 1;

        return $template->width > 0 && $template->height > 0 ? [0, 0, $template->width * $points, $template->height * $points] : 'a4';
    }

    public static function filename(Invoice $invoice): string
    {
        return 'invoice-' . ($invoice->number ?: $invoice->public_id) . '.pdf';
    }

    /** A credit note, on the same page as its invoice. */
    public static function creditNote(CreditNote $note)
    {
        $note->loadMissing('items');
        $invoice = Invoice::where('uuid', $note->invoice_uuid)->firstOrFail();
        $money   = fn ($amount) => static::money((int) $amount, strtoupper((string) ($note->currency ?: 'USD')));

        return static::write(view('ledger::pdf.invoice', array_merge(static::page($invoice), [
            'title'    => 'Credit note',
            'number'   => $note->number,
            'stamp'    => null,
            'issued'   => $note->date?->format('j M Y'),
            'due'      => null,
            'against'  => $invoice->number,
            'items'    => $note->items->map(fn ($item) => [
                'description' => $item->description,
                'quantity'    => $item->quantity,
                'price'       => $money($item->unit_price),
                'tax'         => (float) $item->tax_rate ? (float) $item->tax_rate . '%' : null,
                'amount'      => $money($item->amount),
            ])->all(),
            'taxLabel' => 'Tax',
            'subtotal' => $money($note->subtotal),
            'tax'      => $money($note->tax),
            'paid'     => null,
            'credit'   => null,
            'dueLabel' => 'Credited',
            'balance'  => $money($note->total_amount),
            'notes'    => $note->reason,
            'terms'    => null,
        ]))->render(), 'a4');
    }

    public static function creditNoteFilename(CreditNote $note): string
    {
        return 'credit-note-' . $note->number . '.pdf';
    }

    /** What the plain page shows. */
    public static function page(Invoice $invoice): array
    {
        $invoice->loadMissing(['customer', 'items', 'order.trackingNumber']);
        $money  = fn ($amount) => static::money((int) $amount, strtoupper((string) ($invoice->currency ?: 'USD')));
        $isVoid = InvoiceEvents::isVoidStatus($invoice->status);
        $rates  = $invoice->items->map(fn ($item) => (float) $item->tax_rate)->filter()->unique();
        $credit = $isVoid ? 0 : max(0, (int) $invoice->total_amount - (int) $invoice->amount_paid - (int) $invoice->balance);

        return [
            'company'  => Company::where('uuid', $invoice->company_uuid)->first()?->name,
            'title'    => 'Invoice',
            'dueLabel' => 'Amount due',
            'against'  => null,
            'number'   => $invoice->number ?: $invoice->public_id,
            'stamp'    => $isVoid ? 'Void' : (['paid' => 'Paid', 'refunded' => 'Refunded'][$invoice->status] ?? null),
            'customer' => ['name' => data_get($invoice, 'customer.name'), 'email' => data_get($invoice, 'customer.email')],
            'issued'   => $invoice->date?->format('j M Y'),
            'due'      => $invoice->due_date?->format('j M Y'),
            'order'    => data_get($invoice, 'order.trackingNumber.tracking_number') ?? data_get($invoice, 'order.public_id'),
            'items'    => $invoice->items->map(fn ($item) => [
                'description' => $item->description,
                'quantity'    => $item->quantity,
                'price'       => $money($item->unit_price),
                'tax'         => (float) $item->tax_rate ? (float) $item->tax_rate . '%' : null,
                'amount'      => $money($item->amount),
            ])->all(),
            'taxLabel' => $rates->count() === 1 ? 'Tax ' . $rates->first() . '%' : 'Tax',
            'subtotal' => $money($invoice->subtotal),
            'tax'      => $money($invoice->tax),
            'paid'     => (int) $invoice->amount_paid > 0 ? $money($invoice->amount_paid) : null,
            'credit'   => $credit > 0 ? $money($credit) : null,
            'balance'  => $money($isVoid ? 0 : $invoice->balance),
            'notes'    => $invoice->notes,
            'terms'    => $invoice->terms,
        ];
    }

    /**
     * Ledger's variables live under `invoice.`; a template saved before that was settled says
     * `ledger-invoice`. Changed on a copy: the stored template is left alone.
     */
    public static function normaliseTemplate(Template $template): Template
    {
        if ($template->context_type === 'invoice') {
            return $template;
        }

        $copy               = clone $template;
        $copy->context_type = 'invoice';

        return $copy;
    }

    /** Some gateways pay in currencies of their own, which the money library does not know. */
    protected static function money(int $amount, string $currency): string
    {
        try {
            return Utils::moneyFormat($amount, $currency);
        } catch (\Throwable) {
            return $currency . ' ' . number_format($amount / 100, 2);
        }
    }
}
