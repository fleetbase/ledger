<?php

namespace Fleetbase\Ledger\Listeners;

use Fleetbase\Ledger\Services\DriverCashService;
use Illuminate\Support\Facades\Log;

/**
 * Fleet-Ops `CashHandoverSaved`: a hand-over at the depot was written. A confirmed hand-in
 * (as counted, short or over) is posted as journal entries once; one questioned after it was
 * posted is reversed. The driver is then checked against the cash limit again.
 *
 * Runs in the request (inside the hand-over's own database transaction when there is one); a
 * failure here is logged and never stops the hand-over.
 */
class PostCashHandover
{
    public function __construct(protected DriverCashService $driverCash)
    {
    }

    public function handle($event): void
    {
        $handover = $event->handover ?? null;
        if (!$handover) {
            return;
        }

        try {
            $this->driverCash->handoverChanged($handover);
        } catch (\Throwable $e) {
            Log::warning('[Ledger] A cash hand-in could not be posted.', ['handover' => $handover->public_id ?? null, 'error' => $e->getMessage()]);
        }

        try {
            $this->driverCash->refreshDriver($handover->company_uuid, $handover->driver_uuid);
        } catch (\Throwable $e) {
            Log::warning('[Ledger] The driver cash limit could not be checked.', ['handover' => $handover->public_id ?? null, 'error' => $e->getMessage()]);
        }
    }
}
