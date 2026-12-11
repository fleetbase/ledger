<?php

namespace Fleetbase\Ledger\Accounting\Listeners;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Events\RefundProcessed;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Invoice;
use Illuminate\Support\Facades\Log;

/**
 * Refunds and credit notes are not synced. When an invoice that is in an accounting system is
 * refunded in Ledger, this leaves a warning in that connection's sync log so a person records
 * the refund there by hand.
 */
class NoteRefundOnSyncedInvoice
{
    public function __construct(protected AccountingProviderRegistry $providers)
    {
    }

    public function handle(RefundProcessed $event): void
    {
        try {
            $invoice = $this->invoice($event);
            if (!$invoice) {
                return;
            }

            $links = AccountingLink::query()
                ->where('local_type', AccountingLink::TYPE_INVOICE)
                ->where('local_uuid', $invoice->uuid)
                ->whereNotNull('external_id')
                ->with('connection')
                ->get();

            foreach ($links as $link) {
                if (!$link->connection) {
                    continue;
                }
                $label  = $this->providers->has($link->connection->provider) ? $this->providers->get($link->connection->provider)->label() : $link->connection->provider;
                // Written the way Ledger's own notifications write an amount.
                $amount = strtoupper((string) ($event->response->currency ?: $invoice->currency ?: 'USD')) . ' ' . number_format(((int) $event->response->amount) / 100, 2);

                AccountingSyncLog::note($link->connection, AccountingSyncLog::LEVEL_WARNING, "Invoice {$invoice->number} was refunded {$amount} in Ledger. Refunds are not synced: handle it manually in {$label}.");
            }
        } catch (\Throwable $e) {
            Log::channel('ledger')->warning('[Accounting sync] A refund could not be noted in the sync log.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The refunded invoice, found the way the refund itself finds it.
     */
    protected function invoice(RefundProcessed $event): ?Invoice
    {
        $id = data_get($event->response->data, 'invoice_uuid')
            ?: data_get($event->response->rawResponse, 'metadata.invoice_uuid')
            ?: data_get($event->response->rawResponse, 'invoice_uuid')
            ?: data_get($event->gatewayTransaction->raw_response, 'invoice_uuid')
            ?: data_get($event->gatewayTransaction->raw_response, 'data.invoice_uuid');

        if (!$id) {
            return null;
        }

        return Invoice::query()->setEagerLoads([])->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first();
    }
}
