<?php

use Fleetbase\Ledger\Listeners\PostCashHandover;
use Fleetbase\Ledger\Listeners\PostDriverCashCollected;
use Fleetbase\Ledger\Listeners\RefreshDriverCashLimit;
use Fleetbase\Ledger\Services\DriverCashService;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Services\LedgerService;
use Fleetbase\TestSupport\LoggerManager;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/** Records what the listeners ask of driver cash, and fails when asked to. */
class DriverCashListenerSpy extends DriverCashService
{
    public array $calls  = [];
    public array $failOn = [];
    public ?int $limit   = 5000;

    public function __construct()
    {
        $ledger = new LedgerService();
        parent::__construct($ledger, new InvoiceService($ledger));
    }

    public function orderCashChanged($order, ?array $collected, $driver = null): void
    {
        $this->record('orderCashChanged', [$order->uuid, $collected, $driver?->uuid]);
    }

    public function handoverChanged($handover): void
    {
        $this->record('handoverChanged', [$handover->uuid]);
    }

    public function refreshDriver(string $companyUuid, ?string $driverUuid): void
    {
        $this->record('refreshDriver', [$companyUuid, $driverUuid]);
    }

    public function settings(string $companyUuid): array
    {
        $this->record('settings', [$companyUuid]);

        return array_merge(static::DEFAULT_SETTINGS, ['limit' => $this->limit]);
    }

    protected function record(string $method, array $arguments): void
    {
        $this->calls[] = [$method, ...$arguments];
        if (in_array($method, $this->failOn, true)) {
            throw new RuntimeException($method . ' failed');
        }
    }
}

/** Orders and their payloads, for the listener that looks the completed order up. */
function bootDriverCashListenersDatabase(): void
{
    $capsule    = new Capsule(Container::getInstance());
    $dispatcher = new Dispatcher(Container::getInstance());
    $capsule->setEventDispatcher($dispatcher);
    Model::setEventDispatcher($dispatcher);
    Model::clearBootedModels();
    $database   = tempnam(sys_get_temp_dir(), 'ledger-driver-cash-listeners-');
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'testing');
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('testing');
    Container::getInstance()->instance('db', $capsule->getDatabaseManager());
    Facade::clearResolvedInstance('db');

    $schema = $capsule->getConnection('testing')->getSchemaBuilder();
    $schema->create('orders', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('driver_assigned_uuid')->nullable();
        $table->string('payload_uuid')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('payloads', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('pickup_uuid')->nullable();
        $table->string('dropoff_uuid')->nullable();
        $table->string('return_uuid')->nullable();
        $table->bigInteger('cod_amount')->nullable();
        $table->string('cod_payment_method')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('places', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->softDeletes();
    });
    // A payload is read with its waypoints, in their order, and its entities.
    foreach (['waypoints', 'entities'] as $tableName) {
        $schema->create($tableName, function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('payload_uuid')->nullable();
            $table->string('place_uuid')->nullable();
            $table->integer('order')->nullable();
            $table->softDeletes();
        });
    }

    Capsule::table('payloads')->insert([
        ['uuid' => 'payload-cash', 'cod_amount' => 4000, 'cod_payment_method' => 'cash'],
        ['uuid' => 'payload-card', 'cod_amount' => 4000, 'cod_payment_method' => 'card'],
    ]);
    Capsule::table('orders')->insert([
        ['uuid' => 'order-cash', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-cash'],
        ['uuid' => 'order-card', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-card'],
        ['uuid' => 'order-unassigned', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => null, 'payload_uuid' => 'payload-cash'],
    ]);
}

function driverCashListenerWarnings(): array
{
    return array_map(fn (array $record) => [$record['level'], $record['message'], $record['context']], LoggerManager::$records);
}

beforeEach(function () {
    LoggerManager::$records = [];
});

test('cash collected on an order is posted and the driver who took it is checked against the limit', function () {
    $driverCash = new DriverCashListenerSpy();
    $listener   = new PostDriverCashCollected($driverCash);
    $order      = (object) ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-assigned'];

    $listener->handle((object) ['order' => null]);
    $listener->handle((object) ['order' => $order, 'collected' => ['amount' => 500], 'driver' => (object) ['uuid' => 'driver-1']]);
    $listener->handle((object) ['order' => $order]);

    expect($driverCash->calls)->toBe([
        ['orderCashChanged', 'order-1', ['amount' => 500], 'driver-1'],
        ['refreshDriver', 'company-1', 'driver-1'],
        ['orderCashChanged', 'order-1', null, null],
        ['refreshDriver', 'company-1', 'driver-assigned'],
    ])
        ->and(LoggerManager::$records)->toBe([]);
});

test('a failure posting collected cash or checking the limit is logged and never stops the driver', function () {
    $driverCash         = new DriverCashListenerSpy();
    $driverCash->failOn = ['orderCashChanged', 'refreshDriver'];
    $listener           = new PostDriverCashCollected($driverCash);

    $listener->handle((object) ['order' => (object) ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1']]);
    $listener->handle((object) ['order' => (object) ['uuid' => 'order-2', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => null]]);

    expect(driverCashListenerWarnings())->toBe([
        ['warning', '[Ledger] Cash collected on an order could not be posted.', ['order' => 'order_one', 'error' => 'orderCashChanged failed']],
        ['warning', '[Ledger] The driver cash limit could not be checked.', ['order' => 'order_one', 'error' => 'refreshDriver failed']],
        ['warning', '[Ledger] Cash collected on an order could not be posted.', ['order' => null, 'error' => 'orderCashChanged failed']],
        ['warning', '[Ledger] The driver cash limit could not be checked.', ['order' => null, 'error' => 'refreshDriver failed']],
    ]);
});

test('a saved hand-over is posted and its driver is checked against the limit, failures only logged', function () {
    $driverCash = new DriverCashListenerSpy();
    $listener   = new PostCashHandover($driverCash);
    $handover   = (object) ['uuid' => 'handover-1', 'public_id' => 'handover_one', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1'];

    $listener->handle((object) []);
    $listener->handle((object) ['handover' => $handover]);

    expect($driverCash->calls)->toBe([
        ['handoverChanged', 'handover-1'],
        ['refreshDriver', 'company-1', 'driver-1'],
    ]);

    $driverCash->failOn = ['handoverChanged', 'refreshDriver'];
    $listener->handle((object) ['handover' => $handover]);
    $listener->handle((object) ['handover' => (object) ['uuid' => 'handover-2', 'company_uuid' => 'company-1', 'driver_uuid' => null]]);

    expect(driverCashListenerWarnings())->toBe([
        ['warning', '[Ledger] A cash hand-in could not be posted.', ['handover' => 'handover_one', 'error' => 'handoverChanged failed']],
        ['warning', '[Ledger] The driver cash limit could not be checked.', ['handover' => 'handover_one', 'error' => 'refreshDriver failed']],
        ['warning', '[Ledger] A cash hand-in could not be posted.', ['handover' => null, 'error' => 'handoverChanged failed']],
        ['warning', '[Ledger] The driver cash limit could not be checked.', ['handover' => null, 'error' => 'refreshDriver failed']],
    ]);
});

test('a completed cash-on-delivery order checks its driver against the limit when the organisation has one', function () {
    bootDriverCashListenersDatabase();
    $driverCash = new DriverCashListenerSpy();
    $listener   = new RefreshDriverCashLimit($driverCash);

    $listener->handle((object) []);
    $listener->handle((object) ['modelUuid' => 'order-missing']);
    $listener->handle((object) ['modelUuid' => 'order-unassigned']);
    $listener->handle((object) ['modelUuid' => 'order-card']);
    $listener->handle((object) ['modelUuid' => 'order-cash']);
    $driverCash->limit = null;
    $listener->handle((object) ['modelUuid' => 'order-cash']);

    expect($driverCash->calls)->toBe([
        ['settings', 'company-1'],
        ['settings', 'company-1'],
        ['refreshDriver', 'company-1', 'driver-1'],
        ['settings', 'company-1'],
    ]);

    $driverCash->limit  = 5000;
    $driverCash->failOn = ['refreshDriver'];
    $listener->handle((object) ['modelUuid' => 'order-cash']);

    expect(driverCashListenerWarnings())->toBe([
        ['warning', '[Ledger] The driver cash limit could not be checked after an order was completed.', ['error' => 'refreshDriver failed']],
    ]);
});
