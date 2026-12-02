<?php

namespace Fleetbase\Ledger\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Ledger\Services\DriverCashService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ledger › Payments › Driver cash, and the cash limit the Cash desk shows.
 *
 *   GET  ledger/int/v1/driver-cash?period=week               figures, each driver's float, hand-ins with their entries
 *   GET  ledger/int/v1/settings/driver-cash-settings         the per-driver cash limit
 *   POST ledger/int/v1/settings/driver-cash-settings
 *
 * The desk itself (the code, the count, confirming) is Fleet-Ops' `fleet-ops/cash-handovers/*`.
 */
class DriverCashController extends Controller
{
    public function __construct(protected DriverCashService $driverCash)
    {
    }

    public function summary(Request $request): JsonResponse
    {
        $period = (string) $request->input('period', 'week');
        if (!in_array($period, ['today', 'week', 'last_week', 'month'], true)) {
            return response()->json(['error' => 'The period must be one of: today, week, last_week, month.'], 422);
        }

        return response()->json($this->driverCash->summary(session('company'), $period));
    }

    public function getSettings(): JsonResponse
    {
        return response()->json(['driverCashSettings' => $this->driverCash->settings(session('company'))]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $request->validate([
            'driverCashSettings'                    => 'required|array',
            'driverCashSettings.limit'              => 'nullable|integer|min:0',
            'driverCashSettings.currency'           => 'nullable|string|size:3',
            'driverCashSettings.near_limit_percent' => 'nullable|integer|min:1|max:100',
            'driverCashSettings.tell_dispatch'      => 'nullable|boolean',
            'driverCashSettings.stop_cod_offers'    => 'nullable|boolean',
        ]);

        return response()->json([
            'status'             => 'ok',
            'driverCashSettings' => $this->driverCash->saveSettings(session('company'), (array) $request->input('driverCashSettings', [])),
        ]);
    }
}
