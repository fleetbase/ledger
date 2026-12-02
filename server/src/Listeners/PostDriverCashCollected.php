<?php

namespace Fleetbase\Ledger\Listeners;

use Fleetbase\Ledger\Services\DriverCashService;
use Illuminate\Support\Facades\Log;

/**
 * Fleet-Ops `CashCollected`: a driver took (or took back) the cash an order asks for. Posts it
 * to the driver's float and checks the driver against the organisation's cash limit.
 *
 * Runs in the request, so the books move with the order; a failure here is logged and never
 * stops the driver recording the cash.
 */
class PostDriverCashCollected
{
    public function __construct(protected DriverCashService $driverCash)
    {
    }

    public function handle($event): void
    {
        $order = $event->order ?? null;
        if (!$order) {
            return;
        }

        try {
            $this->driverCash->orderCashChanged($order, $event->collected ?? null, $event->driver ?? null);
        } catch (\Throwable $e) {
            Log::warning('[Ledger] Cash collected on an order could not be posted.', ['order' => $order->public_id ?? null, 'error' => $e->getMessage()]);
        }

        try {
            $this->driverCash->refreshDriver($order->company_uuid, $event->driver?->uuid ?? $order->driver_assigned_uuid);
        } catch (\Throwable $e) {
            Log::warning('[Ledger] The driver cash limit could not be checked.', ['order' => $order->public_id ?? null, 'error' => $e->getMessage()]);
        }
    }
}
