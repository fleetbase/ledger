<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Ledger\Http\Controllers\LedgerResourceController;
use Fleetbase\Ledger\Models\CreditNote;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Services\CreditNoteService;
use Fleetbase\Ledger\Support\InvoicePdf;
use Fleetbase\Ledger\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Credit notes of an invoice. They are part of the invoice for permissions: whoever may view an
 * invoice sees its credit notes, and whoever may refund one may issue them (`ledger refund invoice`).
 */
class CreditNoteController extends LedgerResourceController
{
    /**
     * The resource whose permissions guard these endpoints.
     *
     * @var string
     */
    public $resource = 'invoice';

    /**
     * The credit notes of an invoice and what of it can still be credited.
     */
    public function forInvoice(string $id, CreditNoteService $service): JsonResponse
    {
        if (!CreditNote::ready()) {
            return response()->json(['credit_notes' => [], 'creditable' => null, 'is_ready' => false]);
        }
        $invoice = $this->invoice($id);
        $notes   = CreditNote::with('items')->where('invoice_uuid', $invoice->uuid)->orderByDesc('id')->get();

        return response()->json([
            'credit_notes' => $notes->map(fn (CreditNote $note) => $service->show($note))->values()->all(),
            'creditable'   => $service->creditable($invoice),
            'can_issue'    => Permissions::refusal('refund') ?? true,
            'is_ready'     => true,
        ]);
    }

    public function show(string $id, CreditNoteService $service): JsonResponse
    {
        return response()->json(['credit_note' => $service->show($this->note($id))]);
    }

    /**
     * Issue a credit note against an invoice. Needs `ledger refund invoice`.
     */
    #[SkipAuthorizationCheck]
    public function issue(string $id, Request $request, CreditNoteService $service): JsonResponse
    {
        if ($why = Permissions::refusal('refund')) {
            return response()->error($why, 403);
        }
        if (!CreditNote::ready()) {
            return response()->error('Credit notes are not set up on this server yet. Run Ledger’s migrations first.', 422);
        }
        $request->validate([
            'lines'                     => 'required|array|min:1',
            'lines.*.invoice_item_uuid' => 'nullable|string',
            'lines.*.quantity'          => 'nullable|integer|min:0',
            'lines.*.description'       => 'nullable|string|max:500',
            'lines.*.amount'            => 'nullable|integer',
            'lines.*.tax_rate'          => 'nullable|numeric|min:0|max:100',
            'reason'                    => 'nullable|string|max:500',
            'notes'                     => 'nullable|string|max:2000',
            'refund'                    => 'nullable|boolean',
        ]);

        try {
            $note = $service->issue($this->invoice($id), [
                'lines'  => array_map(fn ($line) => array_intersect_key((array) $line, array_flip(['invoice_item_uuid', 'quantity', 'description', 'amount', 'tax_rate'])), (array) $request->input('lines')),
                'reason' => $request->input('reason'),
                'notes'  => $request->input('notes'),
                'refund' => $request->boolean('refund', true),
            ]);
        } catch (\InvalidArgumentException $refused) {
            return response()->error($refused->getMessage(), 422);
        }

        return response()->json(['credit_note' => $service->show($note)]);
    }

    /**
     * Try again to pay back what a credit note owes, after a gateway refused. Needs `ledger refund invoice`.
     */
    #[SkipAuthorizationCheck]
    public function retryRefund(string $id, CreditNoteService $service): JsonResponse
    {
        if ($why = Permissions::refusal('refund')) {
            return response()->error($why, 403);
        }
        $note = $this->note($id);
        if ($service->refundOutstanding($note) <= 0) {
            return response()->error("{$note->number} has nothing left to refund.", 422);
        }

        return response()->json(['credit_note' => $service->show($service->refund($note))]);
    }

    /** The credit note as a file. */
    #[SkipAuthorizationCheck]
    public function pdf(string $id)
    {
        if ($why = Permissions::refusal('view')) {
            return response()->error($why, 403);
        }
        $note = $this->note($id);

        return InvoicePdf::creditNote($note)->download(InvoicePdf::creditNoteFilename($note));
    }

    private function invoice(string $id): Invoice
    {
        return Invoice::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    private function note(string $id): CreditNote
    {
        return CreditNote::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id)->orWhere('number', $id))->firstOrFail();
    }
}
