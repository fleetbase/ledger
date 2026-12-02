<?php

use Fleetbase\Ledger\Http\Controllers\Internal\v1\DriverCashController;
use Fleetbase\Ledger\Services\DriverCashService;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Services\LedgerService;
use Illuminate\Http\Request;

class DriverCashControllerRequest extends Request
{
    public array $rules = [];

    public function validate(array $rules, ...$params)
    {
        $this->rules = $rules;

        return $this->all();
    }
}

/** Answers for the organisation in the session, recording what it was asked. */
class DriverCashControllerService extends DriverCashService
{
    public array $calls = [];

    public function __construct()
    {
        $ledger = new LedgerService();
        parent::__construct($ledger, new InvoiceService($ledger));
    }

    public function summary(string $companyUuid, string $period = 'week'): array
    {
        $this->calls[] = ['summary', $companyUuid, $period];

        return ['available' => true, 'period' => ['name' => $period]];
    }

    public function settings(string $companyUuid): array
    {
        $this->calls[] = ['settings', $companyUuid];

        return array_merge(static::DEFAULT_SETTINGS, ['limit' => 5000]);
    }

    public function saveSettings(string $companyUuid, array $input): array
    {
        $this->calls[] = ['saveSettings', $companyUuid, $input];

        return array_merge(static::DEFAULT_SETTINGS, $input);
    }
}

function driverCashControllerJson(mixed $response): array
{
    return json_decode($response->getContent(), true);
}

beforeEach(function () {
    session(['company' => 'company-driver-cash-controller']);
});

test('the driver cash page is summarised for a known period and refuses any other', function () {
    $service    = new DriverCashControllerService();
    $controller = new DriverCashController($service);

    $week    = $controller->summary(Request::create('/ledger/int/v1/driver-cash'));
    $month   = $controller->summary(Request::create('/ledger/int/v1/driver-cash', 'GET', ['period' => 'month']));
    $invalid = $controller->summary(Request::create('/ledger/int/v1/driver-cash', 'GET', ['period' => 'year']));

    expect($week->getStatusCode())->toBe(200)
        ->and(driverCashControllerJson($week))->toBe(['available' => true, 'period' => ['name' => 'week']])
        ->and(driverCashControllerJson($month)['period'])->toBe(['name' => 'month'])
        ->and($invalid->getStatusCode())->toBe(422)
        ->and(driverCashControllerJson($invalid))->toBe(['error' => 'The period must be one of: today, week, last_week, month.'])
        ->and($service->calls)->toBe([
            ['summary', 'company-driver-cash-controller', 'week'],
            ['summary', 'company-driver-cash-controller', 'month'],
        ]);
});

test('the driver cash limit is read and saved for the organisation in the session', function () {
    $service    = new DriverCashControllerService();
    $controller = new DriverCashController($service);
    $request    = DriverCashControllerRequest::create('/ledger/int/v1/settings/driver-cash-settings', 'POST', [
        'driverCashSettings' => ['limit' => 8000, 'tell_dispatch' => true],
    ]);

    $read  = driverCashControllerJson($controller->getSettings());
    $saved = driverCashControllerJson($controller->saveSettings($request));

    expect($read)->toBe(['driverCashSettings' => array_merge(DriverCashService::DEFAULT_SETTINGS, ['limit' => 5000])])
        ->and($saved)->toBe([
            'status'             => 'ok',
            'driverCashSettings' => array_merge(DriverCashService::DEFAULT_SETTINGS, ['limit' => 8000, 'tell_dispatch' => true]),
        ])
        ->and(array_keys($request->rules))->toBe([
            'driverCashSettings',
            'driverCashSettings.limit',
            'driverCashSettings.currency',
            'driverCashSettings.near_limit_percent',
            'driverCashSettings.tell_dispatch',
            'driverCashSettings.stop_cod_offers',
        ])
        ->and($service->calls)->toBe([
            ['settings', 'company-driver-cash-controller'],
            ['saveSettings', 'company-driver-cash-controller', ['limit' => 8000, 'tell_dispatch' => true]],
        ]);
});
