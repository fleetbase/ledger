<?php

namespace Fleetbase\Ledger\Listeners;

use Fleetbase\Ledger\Services\DriverCashService;
use Illuminate\Support\Facades\Log;

/**
 * Fleet-Ops `OrderCompleted`: an order paid in cash on delivery that the driver completed
 * without recording the cash in the app still adds to what they hold, so the driver is checked
 * against the organisation's cash limit again.
 */
class RefreshDriverCashLimit
{
    public function __construct(protected DriverCashService $driverCash)
    {
    }

    public function handle($event): void
    {
        try {
            $orderClass = DriverCashService::ORDER_CLASS;
            $order      = !empty($event->modelUuid) ? $orderClass::where('uuid', $event->modelUuid)->first() : null;
            if (!$order || !$order->driver_assigned_uuid || !$this->driverCash->settings($order->company_uuid)['limit'] || !DriverCashService::isCashOnDelivery($order)) {
                return;
            }
            $this->driverCash->refreshDriver($order->company_uuid, $order->driver_assigned_uuid);
        } catch (\Throwable $e) {
            Log::warning('[Ledger] The driver cash limit could not be checked after an order was completed.', ['error' => $e->getMessage()]);
        }
    }
}
