<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Ledger\Http\Controllers\LedgerResourceController;
use Fleetbase\Ledger\Support\Pallet\Extension;
use Fleetbase\Ledger\Support\Pallet\OrderInvoices;
use Fleetbase\Ledger\Support\Pallet\OrderView;
use Fleetbase\Ledger\Support\Permissions;
use Fleetbase\Pallet\Models\SalesOrder;
use Illuminate\Http\JsonResponse;

/**
 * What Ledger's part of a Pallet sales order asks of Ledger. Answers 404 where Pallet is not installed.
 */
class PalletController extends LedgerResourceController
{
    /**
     * The resource whose permissions guard these endpoints.
     *
     * @var string
     */
    public $resource = 'invoice';

    /** The invoices and credit notes of a sales order. */
    public function salesOrder(string $id): JsonResponse
    {
        return response()->json(['ledger' => OrderView::document($this->order($id))]);
    }

    /** Invoice everything on a sales order that no invoice has billed yet. Needs `ledger create invoice`. */
    #[SkipAuthorizationCheck]
    public function invoiceSalesOrder(string $id): JsonResponse
    {
        if ($why = Permissions::refusal('create')) {
            return response()->error($why, 403);
        }
        $order = $this->order($id);
        if ($why = OrderInvoices::refusal($order)) {
            return response()->error($why, 422);
        }
        $invoice = OrderInvoices::create($order);

        return response()->json(['invoice' => $invoice ? ['id' => $invoice->public_id, 'number' => $invoice->number] : null, 'ledger' => OrderView::document($order)]);
    }

    private function order(string $id): SalesOrder
    {
        abort_unless(Extension::installed() && Extension::ready(), 404);

        return SalesOrder::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }
}
