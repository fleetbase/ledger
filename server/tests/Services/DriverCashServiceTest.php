<?php

use Fleetbase\FleetOps\Models\CashHandover;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\Ledger\Models\Account;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Journal;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Notifications\DriverCashLimitReached;
use Fleetbase\Ledger\Services\DriverCashService;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Services\LedgerService;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\NotificationRegistry;
use Fleetbase\TestSupport\LoggerManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;

const DRIVER_CASH_COMPANY = 'company-driver-cash';

/** A Fleet-Ops without cash hand-overs. */
class DriverCashServiceWithoutFleetOps extends DriverCashService
{
    public static function available(): bool
    {
        return false;
    }
}

/** Records what dispatch was told. */
class DriverCashNotificationSpy implements NotificationDispatcher
{
    public array $sent = [];

    public function send($notifiables, $notification)
    {
        $this->sent[] = [$notifiables, $notification];
    }

    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        $this->send($notifiables, $notification);
    }
}

/** An order whose payload is read through its relation. */
class DriverCashPayloadOrder
{
    public function __construct(public mixed $payload, public bool $loaded = false)
    {
    }

    public function relationLoaded(string $relation): bool
    {
        return $this->loaded;
    }

    public function payload(): object
    {
        return new class($this->payload) {
            public function __construct(private mixed $payload)
            {
            }

            public function first(): mixed
            {
                return $this->payload;
            }
        };
    }
}

if (!function_exists('cache')) {
    function cache(): mixed
    {
        return app('cache');
    }
}

function bootDriverCashDatabase(): void
{
    $capsule    = new Capsule(Container::getInstance());
    $dispatcher = new Dispatcher(Container::getInstance());
    $database   = tempnam(sys_get_temp_dir(), 'ledger-driver-cash-');
    $capsule->setEventDispatcher($dispatcher);
    Model::setEventDispatcher($dispatcher);
    Model::clearBootedModels();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'testing');
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('testing');
    Container::getInstance()->instance('db', $capsule->getDatabaseManager());
    Facade::clearResolvedInstance('db');

    $schema = $capsule->getConnection('testing')->getSchemaBuilder();
    $schema->create('settings', function (Blueprint $table) {
        $table->increments('id');
        $table->string('key')->unique();
        $table->text('value')->nullable();
    });
    $schema->create('companies', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('name')->nullable();
        $table->string('timezone')->nullable();
        $table->string('currency')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('users', function (Blueprint $table) {
        $table->string('uuid')->primary();
        foreach (['company_uuid', 'public_id', 'avatar_uuid', 'name', 'phone', 'email', 'timezone', 'type', 'status', 'last_login'] as $column) {
            $table->string($column)->nullable();
        }
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('drivers', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('user_uuid')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('orders', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('driver_assigned_uuid')->nullable();
        $table->string('payload_uuid')->nullable();
        $table->string('tracking_number_uuid')->nullable();
        $table->string('status')->nullable();
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('payloads', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('pickup_uuid')->nullable();
        $table->string('dropoff_uuid')->nullable();
        $table->string('return_uuid')->nullable();
        $table->bigInteger('cod_amount')->nullable();
        $table->string('cod_currency')->nullable();
        $table->string('cod_payment_method')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('places', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('name')->nullable();
        $table->string('street1')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('tracking_numbers', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('tracking_number')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    foreach (['templates', 'customers'] as $tableName) {
        $schema->create($tableName, function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->softDeletes();
            $table->timestamps();
        });
    }
    foreach (['waypoints', 'entities'] as $tableName) {
        $schema->create($tableName, function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('payload_uuid')->nullable();
            $table->string('place_uuid')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
    $schema->create('cash_handovers', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('driver_uuid')->nullable();
        $table->string('received_by_name')->nullable();
        $table->string('method')->nullable();
        $table->string('status')->default('waiting');
        $table->string('currency')->nullable();
        $table->bigInteger('amount_expected')->default(0);
        $table->bigInteger('amount_counted')->nullable();
        $table->bigInteger('difference')->nullable();
        $table->text('orders')->nullable();
        $table->text('meta')->nullable();
        $table->timestamp('handed_at')->nullable();
        $table->timestamp('confirmed_at')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('ledger_accounts', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid');
        $table->string('name');
        $table->string('code');
        $table->string('type');
        $table->text('description')->nullable();
        $table->boolean('is_system_account')->default(false);
        $table->bigInteger('balance')->default(0);
        $table->string('currency')->nullable();
        $table->string('status')->default('active');
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('ledger_journals', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('transaction_uuid')->nullable();
        $table->string('debit_account_uuid');
        $table->string('credit_account_uuid');
        $table->string('number')->nullable();
        $table->string('type')->nullable();
        $table->string('status')->nullable();
        $table->string('reference')->nullable();
        $table->text('memo')->nullable();
        $table->boolean('is_system_entry')->default(true);
        $table->bigInteger('amount');
        $table->string('currency')->nullable();
        $table->text('description')->nullable();
        $table->date('entry_date')->nullable();
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('ledger_invoices', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('customer_uuid')->nullable();
        $table->string('customer_type')->nullable();
        $table->string('order_uuid')->nullable();
        $table->string('transaction_uuid')->nullable();
        $table->string('template_uuid')->nullable();
        $table->string('number')->nullable()->unique();
        $table->date('date')->nullable();
        $table->date('due_date')->nullable();
        $table->bigInteger('subtotal')->default(0);
        $table->bigInteger('tax')->default(0);
        $table->bigInteger('total_amount')->default(0);
        $table->bigInteger('amount_paid')->default(0);
        $table->bigInteger('balance')->default(0);
        $table->string('currency')->nullable();
        $table->string('status')->default('draft');
        $table->text('notes')->nullable();
        $table->text('terms')->nullable();
        $table->text('meta')->nullable();
        $table->timestamp('sent_at')->nullable();
        $table->timestamp('paid_at')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('ledger_invoice_items', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('invoice_uuid');
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('transactions', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid')->nullable();
        foreach (['owner_uuid', 'owner_type', 'customer_uuid', 'customer_type', 'payer_uuid', 'payer_type', 'payee_uuid', 'payee_type', 'subject_uuid', 'subject_type', 'context_uuid', 'context_type'] as $column) {
            $table->string($column)->nullable();
        }
        $table->bigInteger('amount')->default(0);
        $table->bigInteger('net_amount')->default(0);
        $table->string('currency')->nullable();
        $table->text('description')->nullable();
        $table->string('type')->nullable();
        $table->string('direction')->nullable();
        $table->string('status')->nullable();
        $table->string('settlement_status')->nullable();
        $table->string('payment_method')->nullable();
        $table->string('reference')->nullable();
        $table->timestamp('settled_at')->nullable();
        $table->bigInteger('settled_amount')->nullable();
        $table->string('settled_currency')->nullable();
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    Capsule::table('companies')->insert(['uuid' => DRIVER_CASH_COMPANY, 'name' => 'Cash Couriers', 'currency' => 'MNT', 'created_at' => now(), 'updated_at' => now()]);
}

function driverCashService(): DriverCashService
{
    $ledger = new LedgerService();

    return new DriverCashService($ledger, new InvoiceService($ledger));
}

function driverCashDriver(string $uuid, ?string $name = 'Bat Erdene', string $company = DRIVER_CASH_COMPANY): Driver
{
    Capsule::table('users')->insert(['uuid' => 'user-' . $uuid, 'company_uuid' => $company, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    Capsule::table('drivers')->insert(['uuid' => $uuid, 'public_id' => 'driver_' . $uuid, 'company_uuid' => $company, 'user_uuid' => 'user-' . $uuid, 'created_at' => now(), 'updated_at' => now()]);

    return Driver::where('uuid', $uuid)->first();
}

function driverCashOrderRow(string $uuid, array $attributes = []): void
{
    Capsule::table('orders')->insert(array_merge([
        'uuid'                 => $uuid,
        'public_id'            => 'order_' . $uuid,
        'company_uuid'         => DRIVER_CASH_COMPANY,
        'driver_assigned_uuid' => null,
        'status'               => 'completed',
        'meta'                 => '{}',
        'created_at'           => now(),
        'updated_at'           => now(),
    ], $attributes));
}

/**
 * An order of the driver's with its payload, as Fleet-Ops reads what a driver holds
 * (`CashHandovers::heldOrders()`): held when completed with cash on delivery on its payload
 * (`$payload`), or when the driver recorded taking cash in the app (`$recorded`, the order's
 * `cash_collected`), until a hand-over covers it.
 */
function driverCashOrderWithPayload(string $uuid, string $driverUuid, array $payload = [], ?array $recorded = null, array $attributes = []): void
{
    Capsule::table('payloads')->insert(array_merge([
        'uuid'               => 'payload-' . $uuid,
        'cod_amount'         => null,
        'cod_currency'       => null,
        'cod_payment_method' => null,
        'created_at'         => now(),
        'updated_at'         => now(),
    ], $payload));
    driverCashOrderRow($uuid, array_merge([
        'driver_assigned_uuid' => $driverUuid,
        'payload_uuid'         => 'payload-' . $uuid,
        'meta'                 => $recorded ? json_encode(['cash_collected' => $recorded]) : '{}',
    ], $attributes));
}

function driverCashHandover(array $attributes = []): CashHandover
{
    $handover = new CashHandover();
    $handover->forceFill(array_merge([
        'uuid'            => (string) Str::uuid(),
        'public_id'       => 'handover_' . Str::random(6),
        'company_uuid'    => DRIVER_CASH_COMPANY,
        'driver_uuid'     => 'driver-cash-1',
        'status'          => 'waiting',
        'currency'        => 'MNT',
        'amount_expected' => 0,
        'orders'          => [],
    ], $attributes));
    $handover->save();

    return $handover;
}

function driverCashInvoice(array $attributes = []): Invoice
{
    return Invoice::withoutEvents(function () use ($attributes) {
        $invoice = new Invoice();
        $invoice->forceFill(array_merge([
            'uuid'          => (string) Str::uuid(),
            'company_uuid'  => DRIVER_CASH_COMPANY,
            'customer_uuid' => 'customer-driver-cash',
            'customer_type' => 'customer',
            'number'        => 'INV-' . Str::random(6),
            'date'          => '2026-11-01',
            'currency'      => 'MNT',
            'status'        => 'sent',
            'subtotal'      => 1000,
            'total_amount'  => 1000,
            'amount_paid'   => 0,
            'balance'       => 1000,
        ], $attributes));
        $invoice->save();

        return $invoice;
    });
}

function driverCashJournals(?string $type = null): Illuminate\Support\Collection
{
    return Journal::query()->when($type, fn ($q) => $q->where('type', $type))->orderBy('created_at')->orderBy('number')->get();
}

function driverCashAccount(string $code): Account
{
    return Account::where('company_uuid', DRIVER_CASH_COMPANY)->where('code', $code)->firstOrFail();
}

function driverCashSettings(mixed $settings): void
{
    Setting::configure('company.' . DRIVER_CASH_COMPANY . '.' . DriverCashService::SETTINGS_KEY, $settings);
}

/** Dispatch's notification settings for the over-the-limit notification: tell one user. */
function driverCashTellUser(string $userUuid): void
{
    NotificationRegistry::register([DriverCashLimitReached::class]);
    $key = Str::camel(str_replace('\\', '', DriverCashLimitReached::class)) . '__' . Str::camel(DriverCashLimitReached::$name);
    Capsule::table('users')->insert(['uuid' => $userUuid, 'company_uuid' => DRIVER_CASH_COMPANY, 'name' => 'Dispatcher', 'created_at' => now(), 'updated_at' => now()]);
    Setting::configure('company.' . DRIVER_CASH_COMPANY . '.notification_settings', [
        $key => ['notifiables' => [['definition' => User::class, 'primaryKey' => 'uuid', 'key' => $userUuid]]],
    ]);
}

function driverCashNotifications(): DriverCashNotificationSpy
{
    $spy = new DriverCashNotificationSpy();
    Container::getInstance()->instance(NotificationDispatcher::class, $spy);

    return $spy;
}

beforeEach(function () {
    bootDriverCashDatabase();
    session(['company' => DRIVER_CASH_COMPANY]);
    Cache::flush();
    LoggerManager::$records = [];
    Container::getInstance()->forgetInstance(NotificationDispatcher::class);
    Carbon::setTestNow('2026-11-18 10:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
    Container::getInstance()->forgetInstance(NotificationDispatcher::class);
});

test('driver cash is available with fleet-ops cash hand-overs and keeps one system account per purpose', function () {
    $service = driverCashService();

    $accounts = [
        $service->driverFloatAccount(DRIVER_CASH_COMPANY),
        $service->inTransitAccount(DRIVER_CASH_COMPANY),
        $service->collectedAccount(DRIVER_CASH_COMPANY),
        $service->overShortAccount(DRIVER_CASH_COMPANY),
        $service->revenueAccount(DRIVER_CASH_COMPANY),
    ];
    $service->driverFloatAccount(DRIVER_CASH_COMPANY);

    expect(DriverCashService::available())->toBeTrue()
        ->and(DriverCashServiceWithoutFleetOps::available())->toBeFalse()
        ->and(array_map(fn (Account $account) => [$account->code, $account->type], $accounts))->toBe([
            ['CASH-DRIVERS', Account::TYPE_ASSET],
            ['CASH-TRANSIT', Account::TYPE_ASSET],
            ['COD-COLLECTED', Account::TYPE_LIABILITY],
            ['CASH-OVER-SHORT', Account::TYPE_EXPENSE],
            ['COD-REVENUE', Account::TYPE_REVENUE],
        ])
        ->and(Account::query()->count())->toBe(5)
        ->and($accounts[0]->is_system_account)->toBeTrue();
});

test('cash collected on an order is posted to the driver float, changed amounts are reversed and reposted, and taking it back reverses it', function () {
    $service = driverCashService();
    $driver  = (object) ['uuid' => 'driver-cash-1', 'public_id' => 'driver_one', 'name' => 'Bat Erdene'];
    $order   = (object) ['uuid' => 'order-cash-1', 'public_id' => 'order_one', 'company_uuid' => DRIVER_CASH_COMPANY, 'driver_assigned_uuid' => 'driver-cash-2', 'meta' => []];

    $service->orderCashChanged($order, ['amount' => 5000, 'currency' => 'EUR', 'at' => '2026-11-17 08:30:00'], $driver);
    $service->orderCashChanged($order, ['amount' => 5000, 'currency' => 'EUR'], $driver);

    $collected = driverCashJournals(DriverCashService::TYPE_COLLECTED);
    expect($collected)->toHaveCount(1)
        ->and($collected[0]->amount)->toBe(5000)
        ->and($collected[0]->currency)->toBe('EUR')
        ->and($collected[0]->description)->toBe('Cash on delivery collected - Order order_one by Bat Erdene')
        ->and($collected[0]->reference)->toBe('order_one')
        ->and($collected[0]->entry_date->toDateString())->toBe('2026-11-17')
        ->and($collected[0]->debit_account_uuid)->toBe(driverCashAccount('CASH-DRIVERS')->uuid)
        ->and($collected[0]->credit_account_uuid)->toBe(driverCashAccount('COD-COLLECTED')->uuid)
        ->and($collected[0]->meta)->toBe([
            'order_uuid'   => 'order-cash-1',
            'order_id'     => 'order_one',
            'driver_uuid'  => 'driver-cash-1',
            'driver_id'    => 'driver_one',
            'subject_uuid' => 'order-cash-1',
            'subject_type' => DriverCashService::ORDER_CLASS,
        ]);

    // A different amount, recorded without the driver: the order's assigned driver and the organisation's currency.
    $service->orderCashChanged($order, ['amount' => 4500]);

    $collected = driverCashJournals(DriverCashService::TYPE_COLLECTED);
    $reversals = driverCashJournals(DriverCashService::TYPE_COLLECTED_REVERSAL);
    expect($collected)->toHaveCount(2)
        ->and($collected[0]->meta['reversed_by'])->toBe($reversals[0]->uuid)
        ->and($reversals[0]->amount)->toBe(5000)
        ->and($reversals[0]->description)->toBe('Cash on delivery changed - Order order_one')
        ->and($reversals[0]->debit_account_uuid)->toBe(driverCashAccount('COD-COLLECTED')->uuid)
        ->and($reversals[0]->meta['reverses'])->toBe($collected[0]->uuid)
        ->and($collected[1]->amount)->toBe(4500)
        ->and($collected[1]->currency)->toBe('MNT')
        ->and($collected[1]->description)->toBe('Cash on delivery collected - Order order_one')
        ->and($collected[1]->meta['driver_uuid'])->toBe('driver-cash-2')
        ->and($collected[1]->entry_date->toDateString())->toBe('2026-11-18');

    // Taken back.
    $service->orderCashChanged($order, null);

    expect(driverCashJournals(DriverCashService::TYPE_COLLECTED_REVERSAL))->toHaveCount(2)
        ->and(driverCashJournals(DriverCashService::TYPE_COLLECTED))->toHaveCount(2)
        ->and(driverCashAccount('CASH-DRIVERS')->balance)->toBe(0);

    // Once the order is in a hand-over the books have moved on.
    $order->meta = ['cash_handover' => 'handover_one'];
    $service->orderCashChanged($order, ['amount' => 9000]);

    expect(driverCashJournals())->toHaveCount(4);
});

test('the organisation currency falls back from accounting settings to the company to dollars', function () {
    $service = driverCashService();
    $order   = fn (string $uuid, string $company) => (object) ['uuid' => $uuid, 'public_id' => null, 'company_uuid' => $company, 'driver_assigned_uuid' => null, 'meta' => null];

    Setting::configure('company.' . DRIVER_CASH_COMPANY . '.ledger.accounting-settings', ['base_currency' => 'GBP']);
    $service->orderCashChanged($order('order-gbp', DRIVER_CASH_COMPANY), ['amount' => 100]);
    $service->orderCashChanged($order('order-usd', 'company-without-record'), ['amount' => 200]);

    $collected = driverCashJournals(DriverCashService::TYPE_COLLECTED);
    expect($collected->pluck('currency')->all())->toBe(['GBP', 'USD'])
        ->and($collected[0]->description)->toBe('Cash on delivery collected - Order order-gbp')
        ->and($collected[0]->reference)->toBeNull();
});

test('a confirmed hand-in moves the float to cash in transit, catches up unrecorded orders, settles open invoices and recognises the rest', function () {
    $service = driverCashService();
    driverCashDriver('driver-cash-1');
    $service->orderCashChanged(
        (object) ['uuid' => 'order-recorded', 'public_id' => 'order_recorded', 'company_uuid' => DRIVER_CASH_COMPANY, 'driver_assigned_uuid' => 'driver-cash-1', 'meta' => []],
        ['amount' => 3000, 'currency' => 'MNT']
    );
    $invoice = driverCashInvoice(['order_uuid' => 'order-recorded', 'total_amount' => 2000, 'balance' => 2000, 'number' => 'INV-COD-1']);
    driverCashInvoice(['order_uuid' => 'order-unrecorded', 'currency' => 'EUR', 'number' => 'INV-OTHER-CURRENCY']);

    $handover = driverCashHandover([
        'status'          => 'confirmed',
        'public_id'       => 'handover_one',
        'amount_expected' => 5000,
        'confirmed_at'    => '2026-11-18 09:00:00',
        'orders'          => [
            ['uuid' => 'order-recorded', 'id' => 'order_recorded', 'amount' => 3000],
            ['uuid' => 'order-unrecorded', 'id' => 'order_unrecorded', 'amount' => 2000, 'collected_at' => '2026-11-16 12:00:00'],
            ['id' => 'order_without_uuid', 'amount' => 700],
            ['uuid' => 'order-nothing', 'amount' => 0],
        ],
    ]);

    $service->handoverChanged($handover);

    $catchUp = driverCashJournals(DriverCashService::TYPE_COLLECTED)->firstWhere('meta.order_uuid', 'order-unrecorded');
    $handin  = driverCashJournals(DriverCashService::TYPE_HANDIN);
    $payment = driverCashJournals(DriverCashService::TYPE_INVOICE_PAYMENT);
    $revenue = driverCashJournals(DriverCashService::TYPE_REVENUE);
    $invoice->refresh();

    expect($catchUp->meta['catch_up'])->toBeTrue()
        ->and($catchUp->amount)->toBe(2000)
        ->and($catchUp->currency)->toBe('MNT')
        ->and($catchUp->entry_date->toDateString())->toBe('2026-11-16')
        ->and($catchUp->description)->toBe('Cash on delivery collected - Order order_unrecorded by Bat Erdene')
        ->and($handin)->toHaveCount(1)
        ->and($handin[0]->amount)->toBe(5000)
        ->and($handin[0]->description)->toBe('Cash handed in by Bat Erdene - handover_one')
        ->and($handin[0]->debit_account_uuid)->toBe(driverCashAccount('CASH-TRANSIT')->uuid)
        ->and($handin[0]->credit_account_uuid)->toBe(driverCashAccount('CASH-DRIVERS')->uuid)
        ->and($handin[0]->meta)->toBe([
            'handover_uuid' => $handover->uuid,
            'handover_id'   => 'handover_one',
            'driver_uuid'   => 'driver-cash-1',
            'driver_id'     => 'driver_driver-cash-1',
            'subject_uuid'  => $handover->uuid,
            'subject_type'  => DriverCashService::HANDOVER_CLASS,
        ])
        ->and(driverCashJournals(DriverCashService::TYPE_HANDIN_DIFFERENCE))->toHaveCount(0)
        ->and($payment)->toHaveCount(1)
        ->and($payment[0]->amount)->toBe(2000)
        ->and($payment[0]->debit_account_uuid)->toBe(driverCashAccount('COD-COLLECTED')->uuid)
        ->and($payment[0]->meta)->toMatchArray([
            'handover_uuid'         => $handover->uuid,
            'order_uuid'            => 'order-recorded',
            'invoice_uuid'          => $invoice->uuid,
            'invoice_number'        => 'INV-COD-1',
            'invoice_status_before' => 'sent',
            'cash_on_delivery'      => true,
        ])
        ->and($invoice->status)->toBe('paid')
        ->and((int) $invoice->balance)->toBe(0)
        ->and(Transaction::where('uuid', $payment[0]->transaction_uuid)->value('payment_method'))->toBe('cash')
        ->and($revenue)->toHaveCount(1)
        ->and($revenue[0]->amount)->toBe(3000)
        ->and($revenue[0]->description)->toBe('Cash on delivery revenue from Bat Erdene - handover_one')
        ->and($revenue[0]->credit_account_uuid)->toBe(driverCashAccount('COD-REVENUE')->uuid)
        ->and(driverCashAccount('CASH-DRIVERS')->balance)->toBe(0)
        ->and(driverCashAccount('COD-COLLECTED')->balance)->toBe(0);

    // Saved again: posted once.
    $service->handoverChanged($handover);

    expect(driverCashJournals())->toHaveCount(5);
});

test('a hand-in posted before recognition existed is recognised on its next save', function () {
    $service  = driverCashService();
    $handover = driverCashHandover(['status' => 'confirmed', 'public_id' => 'handover_legacy', 'driver_uuid' => 'driver-missing', 'currency' => null, 'amount_expected' => 1200]);
    $handover->setRelation('driver', null);

    $service->handoverChanged($handover);
    Journal::whereIn('type', [DriverCashService::TYPE_REVENUE])->forceDelete();
    expect($service->recognitionJournals($handover->uuid))->toHaveCount(0);

    $service->handoverChanged($handover);

    $revenue = $service->recognitionJournals($handover->uuid);
    expect($revenue)->toHaveCount(1)
        ->and($revenue[0]->amount)->toBe(1200)
        ->and($revenue[0]->currency)->toBe('MNT')
        ->and($revenue[0]->description)->toBe('Cash on delivery revenue from a driver - handover_legacy')
        ->and($service->handinJournals($handover->uuid)[0]->description)->toBe('Cash handed in by a driver - handover_legacy');
});

test('a short hand-in posts the shortfall to cash over and short and an over hand-in posts the extra', function () {
    $service = driverCashService();
    $driver  = driverCashDriver('driver-cash-1', null);

    $short = driverCashHandover(['status' => 'short', 'public_id' => 'handover_short', 'amount_expected' => 5000, 'amount_counted' => 4200]);
    $short->setRelation('driver', $driver);
    $over  = driverCashHandover(['status' => 'over', 'public_id' => 'handover_over', 'amount_expected' => 1000, 'amount_counted' => 1300]);
    $empty = driverCashHandover(['status' => 'confirmed', 'public_id' => 'handover_empty', 'amount_expected' => 0, 'amount_counted' => 0]);

    $service->handoverChanged($short);
    $service->handoverChanged($over);
    $service->handoverChanged($empty);

    $shortEntries = $service->handinJournals($short->uuid);
    $overEntries  = $service->handinJournals($over->uuid);
    $overShort    = driverCashAccount('CASH-OVER-SHORT')->uuid;

    expect($shortEntries->map(fn (Journal $journal) => [$journal->type, $journal->amount, $journal->description])->all())->toBe([
        [DriverCashService::TYPE_HANDIN, 4200, 'Cash handed in by driver_driver-cash-1 - handover_short'],
        [DriverCashService::TYPE_HANDIN_DIFFERENCE, 800, 'Cash short from driver_driver-cash-1 - handover_short'],
    ])
        ->and($shortEntries[1]->debit_account_uuid)->toBe($overShort)
        ->and($overEntries->map(fn (Journal $journal) => [$journal->type, $journal->amount, $journal->description])->all())->toBe([
            [DriverCashService::TYPE_HANDIN, 1000, 'Cash handed in by driver_driver-cash-1 - handover_over'],
            [DriverCashService::TYPE_HANDIN_DIFFERENCE, 300, 'Cash over from driver_driver-cash-1 - handover_over'],
        ])
        ->and($overEntries[1]->credit_account_uuid)->toBe($overShort)
        ->and($service->recognitionJournals($short->uuid)->pluck('amount')->all())->toBe([5000])
        ->and($service->recognitionJournals($over->uuid)->pluck('amount')->all())->toBe([1000])
        ->and($service->handinJournals($empty->uuid))->toHaveCount(0)
        ->and($service->recognitionJournals($empty->uuid))->toHaveCount(0);
});

test('a hand-in questioned after it was posted is reversed and the invoices it settled owe the cash again', function () {
    $service = driverCashService();
    driverCashDriver('driver-cash-1');
    $paidInFull = driverCashInvoice(['order_uuid' => 'order-a', 'total_amount' => 1000, 'balance' => 1000, 'number' => 'INV-A', 'status' => 'overdue']);
    $partly     = driverCashInvoice(['order_uuid' => 'order-b', 'total_amount' => 3000, 'amount_paid' => 1000, 'balance' => 2000, 'number' => 'INV-B']);
    $handover   = driverCashHandover([
        'status'          => 'confirmed',
        'public_id'       => 'handover_questioned',
        'amount_expected' => 4000,
        'orders'          => [
            ['uuid' => 'order-a', 'id' => 'order_a', 'amount' => 1000],
            ['uuid' => 'order-b', 'id' => 'order_b', 'amount' => 1500],
            ['uuid' => 'order-c', 'id' => 'order_c', 'amount' => 1500],
        ],
    ]);
    $service->handoverChanged($handover);

    expect($paidInFull->refresh()->status)->toBe('paid')
        ->and($partly->refresh()->status)->toBe('partial')
        ->and((int) $partly->balance)->toBe(500);

    // A payment whose transaction and invoice are gone is still taken back.
    $orphan     = driverCashJournals(DriverCashService::TYPE_INVOICE_PAYMENT)->firstWhere('meta.order_uuid', 'order-b');
    $orphanCopy = $orphan->replicate();
    $orphanCopy->forceFill(['uuid' => (string) Str::uuid(), 'public_id' => null, 'number' => null, 'transaction_uuid' => null, 'meta' => array_merge($orphan->meta, ['invoice_uuid' => 'invoice-gone'])])->save();

    $handover->status = 'disputed';
    $service->handoverChanged($handover);

    $paidInFull->refresh();
    $partly->refresh();
    $reversals = driverCashJournals(DriverCashService::TYPE_REVENUE_REVERSAL);

    expect(driverCashJournals(DriverCashService::TYPE_HANDIN_REVERSAL))->toHaveCount(1)
        ->and(driverCashJournals(DriverCashService::TYPE_HANDIN_REVERSAL)[0]->description)->toBe('Hand-in questioned - handover_questioned')
        ->and($reversals)->toHaveCount(4)
        ->and($paidInFull->status)->toBe('overdue')
        ->and((int) $paidInFull->balance)->toBe(1000)
        ->and($paidInFull->paid_at)->toBeNull()
        ->and($partly->status)->toBe('partial')
        ->and((int) $partly->amount_paid)->toBe(1000)
        ->and((int) $partly->balance)->toBe(2000)
        ->and(Transaction::where('type', 'invoice_payment')->pluck('status')->unique()->values()->all())->toBe([Transaction::STATUS_REVERSED])
        ->and($service->handinJournals($handover->uuid)->every(fn (Journal $journal) => isset($journal->meta['reversed_by'])))->toBeTrue()
        ->and(driverCashAccount('CASH-TRANSIT')->balance)->toBe(0);

    // Questioned again, or confirmed again after it was reversed: nothing more moves.
    $service->handoverChanged($handover);
    $handover->status = 'confirmed';
    $service->handoverChanged($handover);
    $handover->status = 'waiting';
    $service->handoverChanged($handover);

    expect(driverCashJournals(DriverCashService::TYPE_REVENUE_REVERSAL))->toHaveCount(4)
        ->and(driverCashJournals(DriverCashService::TYPE_HANDIN))->toHaveCount(1);
});

test('an invoice falls back to sent when it is owed again without the status it had before', function () {
    $service  = driverCashService();
    $invoice  = driverCashInvoice(['order_uuid' => 'order-a', 'total_amount' => 1000, 'balance' => 1000]);
    $handover = driverCashHandover(['status' => 'confirmed', 'amount_expected' => 1000, 'orders' => [['uuid' => 'order-a', 'amount' => 1000]]]);
    $service->handoverChanged($handover);
    $payment       = driverCashJournals(DriverCashService::TYPE_INVOICE_PAYMENT)->first();
    $payment->meta = collect($payment->meta)->except('invoice_status_before')->all();
    $payment->save();

    $handover->status = 'disputed';
    $service->handoverChanged($handover);

    expect($invoice->refresh()->status)->toBe('sent');
});

test('floats add up what each driver holds and the hand-ins waiting at the depot', function () {
    $service = driverCashService();
    driverCashSettings(['limit' => 10000, 'currency' => null]);
    driverCashDriver('driver-cash-1', 'Bat Erdene');
    driverCashDriver('driver-cash-2', 'Saraa');
    driverCashDriver('driver-cash-3', 'Nothing Held');
    driverCashDriver('driver-cash-4', 'Only Waiting');
    driverCashDriver('driver-other-company', 'Elsewhere', 'company-elsewhere');
    // What each driver holds: cash recorded in the app, and orders completed with cash on delivery.
    driverCashOrderWithPayload('order-1', 'driver-cash-1', [], ['amount' => 3000, 'currency' => 'MNT', 'at' => '2026-11-15T08:00:00.000000Z']);
    driverCashOrderWithPayload('order-1-unrecorded', 'driver-cash-1', ['cod_amount' => 2000]);
    driverCashOrderWithPayload('order-1-euro', 'driver-cash-1', ['cod_amount' => 900, 'cod_currency' => 'EUR', 'cod_payment_method' => 'cash'], null, ['updated_at' => '2026-11-17 08:00:00']);
    driverCashOrderWithPayload('order-2', 'driver-cash-2', ['cod_amount' => 9000, 'cod_payment_method' => 'card'], ['amount' => 9500], ['status' => 'dispatched']);
    // Not held: paid by card, completed too long ago, already in a hand-over, another organisation's driver.
    driverCashOrderWithPayload('order-3', 'driver-cash-3', ['cod_amount' => 4000, 'cod_payment_method' => 'card']);
    driverCashOrderWithPayload('order-old', 'driver-cash-3', ['cod_amount' => 4000, 'cod_payment_method' => 'cash'], null, ['updated_at' => now()->subDays(60)]);
    driverCashOrderWithPayload('order-handed-in', 'driver-cash-1', ['cod_amount' => 6000, 'cod_currency' => 'MNT', 'cod_payment_method' => 'cash']);
    driverCashOrderWithPayload('order-other', 'driver-other-company', ['cod_amount' => 100, 'cod_currency' => 'MNT', 'cod_payment_method' => 'cash']);
    driverCashHandover(['driver_uuid' => 'driver-cash-1', 'amount_expected' => 6000, 'currency' => 'MNT', 'handed_at' => '2026-11-16 07:00:00', 'orders' => [['uuid' => 'order-handed-in', 'amount' => 6000]]]);
    driverCashHandover(['driver_uuid' => 'driver-cash-1', 'amount_expected' => 400, 'currency' => 'EUR']);
    driverCashHandover(['driver_uuid' => 'driver-other-company', 'amount_expected' => 100, 'currency' => 'MNT']);
    driverCashHandover(['driver_uuid' => 'driver-cash-4', 'amount_expected' => 700, 'currency' => null]);
    driverCashHandover(['driver_uuid' => 'driver-cash-4', 'status' => 'confirmed', 'amount_expected' => 99999]);

    $floats = $service->floats(DRIVER_CASH_COMPANY);

    expect($floats->all())->toBe([
        [
            'id'          => 'driver_driver-cash-1',
            'uuid'        => 'driver-cash-1',
            'name'        => 'Bat Erdene',
            'orders'      => 3,
            'currency'    => 'MNT',
            'holding'     => 11000,
            'held'        => 5000,
            'waiting'     => 6000,
            'since'       => '2026-11-15T08:00:00.000000Z',
            'limit_state' => 'over',
        ],
        [
            'id'          => 'driver_driver-cash-2',
            'uuid'        => 'driver-cash-2',
            'name'        => 'Saraa',
            'orders'      => 1,
            'currency'    => null,
            'holding'     => 9500,
            'held'        => 9500,
            'waiting'     => 0,
            // Recorded without a time: Fleet-Ops gives when the order last changed.
            'since'       => '2026-11-18T10:00:00.000000Z',
            'limit_state' => 'near',
        ],
        [
            'id'          => 'driver_driver-cash-4',
            'uuid'        => 'driver-cash-4',
            'name'        => 'Only Waiting',
            'orders'      => 0,
            'currency'    => null,
            'holding'     => 700,
            'held'        => 0,
            'waiting'     => 700,
            'since'       => '2026-11-18T10:00:00.000000Z',
            'limit_state' => null,
        ],
    ]);
});

test('driver cash settings are normalised when read and saved, and saving works out again who is over the limit', function () {
    $service = driverCashService();

    expect($service->settings(DRIVER_CASH_COMPANY))->toBe(DriverCashService::DEFAULT_SETTINGS);

    driverCashSettings('not settings');
    expect($service->settings(DRIVER_CASH_COMPANY))->toBe(DriverCashService::DEFAULT_SETTINGS);

    driverCashSettings(['limit' => '0', 'currency' => '', 'near_limit_percent' => 0, 'tell_dispatch' => 1, 'unknown' => 'dropped']);
    expect($service->settings(DRIVER_CASH_COMPANY))->toBe([
        'limit'              => null,
        'currency'           => null,
        'near_limit_percent' => 1,
        'tell_dispatch'      => true,
        'stop_cod_offers'    => false,
    ]);

    driverCashDriver('driver-cash-1');
    driverCashOrderWithPayload('order-1', 'driver-cash-1', ['cod_amount' => 6000, 'cod_currency' => 'MNT', 'cod_payment_method' => 'cash']);
    Cache::put('ledger:driver-cash:over:' . DRIVER_CASH_COMPANY, ['driver-stale' => 1]);
    $notifications = driverCashNotifications();

    $saved = $service->saveSettings(DRIVER_CASH_COMPANY, ['limit' => '5000', 'currency' => 'mnt', 'near_limit_percent' => 250, 'stop_cod_offers' => 'yes']);

    expect($saved)->toBe([
        'limit'              => 5000,
        'currency'           => 'MNT',
        'near_limit_percent' => 100,
        'tell_dispatch'      => true,
        'stop_cod_offers'    => true,
    ])
        ->and($service->settings(DRIVER_CASH_COMPANY))->toBe($saved)
        ->and($service->driversOverLimit(DRIVER_CASH_COMPANY))->toBe(['driver-cash-1'])
        ->and($notifications->sent)->toBe([]);

    $service->saveSettings(DRIVER_CASH_COMPANY, ['limit' => '']);
    expect($service->settings(DRIVER_CASH_COMPANY)['limit'])->toBeNull()
        ->and($service->driversOverLimit(DRIVER_CASH_COMPANY))->toBe([]);
});

test('the limit state is over above the limit, near from its share of it, and nothing without a limit or in another currency', function () {
    $service  = driverCashService();
    $settings = ['limit' => 1000, 'currency' => 'MNT', 'near_limit_percent' => 80];

    expect($service->limitState(['limit' => null, 'currency' => null], 5000, 'MNT'))->toBeNull()
        ->and($service->limitState($settings, 5000, 'EUR'))->toBeNull()
        ->and($service->limitState($settings, 1001, 'MNT'))->toBe('over')
        ->and($service->limitState($settings, 1000, null))->toBe('near')
        ->and($service->limitState($settings, 800, 'MNT'))->toBe('near')
        ->and($service->limitState($settings, 799, 'MNT'))->toBeNull()
        ->and($service->limitState(array_merge($settings, ['currency' => null]), 2000, 'EUR'))->toBe('over');
});

test('refreshing a driver keeps the over-limit list and tells dispatch once when they go over', function () {
    $service = driverCashService();
    $overKey = 'ledger:driver-cash:over:' . DRIVER_CASH_COMPANY;
    driverCashDriver('driver-cash-1');
    driverCashTellUser('user-dispatch');
    $notifications = driverCashNotifications();

    // Nothing to do without a driver, or without a limit (an old list is cleared).
    Cache::put($overKey, ['driver-cash-1' => 9000]);
    $service->refreshDriver(DRIVER_CASH_COMPANY, null);
    expect(Cache::get($overKey))->toBe(['driver-cash-1' => 9000]);
    $service->refreshDriver(DRIVER_CASH_COMPANY, 'driver-cash-1');
    expect(Cache::has($overKey))->toBeFalse();
    $service->refreshDriver(DRIVER_CASH_COMPANY, 'driver-cash-1');
    expect(Cache::has($overKey))->toBeFalse();

    driverCashSettings(['limit' => 5000, 'tell_dispatch' => true, 'stop_cod_offers' => true]);
    $service->refreshDriver(DRIVER_CASH_COMPANY, 'driver-unknown');
    expect(Cache::has($overKey))->toBeFalse();

    // Over: held in the app plus waiting at the depot, in the driver's currency.
    driverCashOrderWithPayload('order-held', 'driver-cash-1', [], ['amount' => 4000, 'currency' => 'MNT', 'at' => '2026-11-17T08:00:00.000000Z']);
    driverCashOrderWithPayload('order-held-euro', 'driver-cash-1', ['cod_amount' => 700, 'cod_currency' => 'EUR', 'cod_payment_method' => 'cash']);
    driverCashHandover(['driver_uuid' => 'driver-cash-1', 'amount_expected' => 1500, 'currency' => 'MNT']);
    driverCashHandover(['driver_uuid' => 'driver-cash-1', 'amount_expected' => 300, 'currency' => null]);
    driverCashHandover(['driver_uuid' => 'driver-cash-1', 'amount_expected' => 800, 'currency' => 'EUR']);
    $service->refreshDriver(DRIVER_CASH_COMPANY, 'driver-cash-1');
    $service->refreshDriver(DRIVER_CASH_COMPANY, 'driver-cash-1');

    expect(Cache::get($overKey))->toBe(['driver-cash-1' => 5800])
        ->and($service->driversOverLimit(DRIVER_CASH_COMPANY))->toBe(['driver-cash-1'])
        ->and($notifications->sent)->toHaveCount(1)
        ->and($notifications->sent[0][0]->uuid)->toBe('user-dispatch')
        ->and($notifications->sent[0][1])->toBeInstanceOf(DriverCashLimitReached::class)
        ->and($notifications->sent[0][1]->driver->uuid)->toBe('driver-cash-1')
        ->and($notifications->sent[0][1]->context)->toBe(['holding' => 5800, 'limit' => 5000, 'currency' => 'MNT', 'stop_cod_offers' => true]);

    // Under again, against the organisation's own currency.
    driverCashSettings(['limit' => 5000, 'currency' => 'EUR', 'tell_dispatch' => true]);
    $service->refreshDriver(DRIVER_CASH_COMPANY, 'driver-cash-1');

    expect(Cache::get($overKey))->toBe([])
        ->and($notifications->sent)->toHaveCount(1);
});

test('remembering floats tells dispatch about drivers who have just gone over, and a failure to tell is only logged', function () {
    $service = driverCashService();
    $overKey = 'ledger:driver-cash:over:' . DRIVER_CASH_COMPANY;
    driverCashDriver('driver-cash-1');
    driverCashDriver('driver-cash-2');
    driverCashTellUser('user-dispatch');
    $floats = collect([
        ['uuid' => 'driver-cash-1', 'holding' => 7000, 'currency' => 'MNT', 'limit_state' => 'over'],
        ['uuid' => 'driver-cash-2', 'holding' => 8000, 'currency' => null, 'limit_state' => 'over'],
        ['uuid' => 'driver-gone', 'holding' => 9000, 'currency' => 'MNT', 'limit_state' => 'over'],
        ['uuid' => 'driver-cash-3', 'holding' => 100, 'currency' => 'MNT', 'limit_state' => 'near'],
    ]);

    // Not told when the organisation doesn't ask for it.
    driverCashSettings(['limit' => 5000, 'currency' => 'MNT']);
    $service->rememberOver(DRIVER_CASH_COMPANY, $floats);
    expect(Cache::get($overKey))->toBe(['driver-cash-1' => 7000, 'driver-cash-2' => 8000, 'driver-gone' => 9000]);

    driverCashSettings(['limit' => 5000, 'currency' => 'MNT', 'tell_dispatch' => true]);
    Cache::put($overKey, ['driver-cash-1' => 7000]);
    $service->rememberOver(DRIVER_CASH_COMPANY, $floats);

    expect(LoggerManager::$records)->toHaveCount(1)
        ->and(LoggerManager::$records[0]['level'])->toBe('warning')
        ->and(LoggerManager::$records[0]['message'])->toBe('[Ledger] Dispatch could not be told a driver is over the cash limit.')
        ->and(LoggerManager::$records[0]['context']['driver'])->toBe('driver_driver-cash-2');

    $notifications = driverCashNotifications();
    Cache::put($overKey, ['driver-cash-1' => 7000]);
    $service->rememberOver(DRIVER_CASH_COMPANY, $floats);

    expect($notifications->sent)->toHaveCount(1)
        ->and($notifications->sent[0][1]->context)->toBe(['holding' => 8000, 'limit' => 5000, 'currency' => 'MNT', 'stop_cod_offers' => false]);
});

test('an order asks for cash on delivery when its payload has a cash amount to collect', function () {
    $payload = fn (?int $amount, ?string $method) => (object) ['cod_amount' => $amount, 'cod_payment_method' => $method];

    expect(DriverCashService::isCashOnDelivery(new DriverCashPayloadOrder(null)))->toBeFalse()
        ->and(DriverCashService::isCashOnDelivery(new DriverCashPayloadOrder($payload(0, 'cash'))))->toBeFalse()
        ->and(DriverCashService::isCashOnDelivery(new DriverCashPayloadOrder($payload(500, 'Card'))))->toBeFalse()
        ->and(DriverCashService::isCashOnDelivery(new DriverCashPayloadOrder($payload(500, 'CASH'))))->toBeTrue()
        ->and(DriverCashService::isCashOnDelivery(new DriverCashPayloadOrder($payload(500, null), true)))->toBeTrue()
        ->and(DriverCashService::isCashOnDelivery(new DriverCashPayloadOrder($payload(500, 'cod'), true)))->toBeTrue();
});

test('the driver cash page says so when fleet-ops has no cash hand-overs', function () {
    $ledger  = new LedgerService();
    $service = new DriverCashServiceWithoutFleetOps($ledger, new InvoiceService($ledger));

    expect($service->summary(DRIVER_CASH_COMPANY))->toBe([
        'available' => false,
        'settings'  => DriverCashService::DEFAULT_SETTINGS,
        'figures'   => null,
        'drivers'   => [],
        'handins'   => [],
    ]);
});

test('the driver cash page sums floats, waiting and settled hand-ins with their entries, and what they recognised', function () {
    $service = driverCashService();
    Capsule::table('companies')->where('uuid', DRIVER_CASH_COMPANY)->update(['timezone' => 'Asia/Ulaanbaatar']);
    driverCashSettings(['limit' => 5000, 'tell_dispatch' => false]);
    driverCashDriver('driver-cash-1', 'Bat Erdene');
    driverCashOrderWithPayload('order-held', 'driver-cash-1', [], ['amount' => 6000, 'currency' => 'MNT', 'at' => '2026-11-18T01:00:00.000000Z']);
    driverCashInvoice(['order_uuid' => 'order-invoiced', 'total_amount' => 500, 'balance' => 500]);

    $waiting   = driverCashHandover(['public_id' => 'handover_waiting', 'driver_uuid' => 'driver-cash-1', 'amount_expected' => 1000, 'handed_at' => '2026-11-18 08:00:00', 'orders' => [['uuid' => 'order-w', 'amount' => 1000]]]);
    $confirmed = driverCashHandover(['public_id' => 'handover_confirmed', 'driver_uuid' => 'driver-cash-1', 'status' => 'confirmed', 'method' => 'code', 'received_by_name' => 'Desk', 'amount_expected' => 2000, 'confirmed_at' => '2026-11-17 09:00:00', 'orders' => [['uuid' => 'order-invoiced', 'amount' => 2000]]]);
    $short     = driverCashHandover(['public_id' => 'handover_short', 'driver_uuid' => 'driver-cash-1', 'status' => 'short', 'amount_expected' => 3000, 'amount_counted' => 2500, 'difference' => -500, 'confirmed_at' => '2026-11-16 09:00:00']);
    $over      = driverCashHandover(['public_id' => 'handover_over', 'driver_uuid' => 'driver-unknown', 'status' => 'over', 'amount_expected' => 1000, 'amount_counted' => 1200, 'difference' => 200, 'confirmed_at' => '2026-11-18 07:00:00']);
    $disputed  = driverCashHandover(['public_id' => 'handover_disputed', 'driver_uuid' => 'driver-cash-1', 'status' => 'disputed', 'amount_expected' => 700]);
    driverCashHandover(['public_id' => 'handover_last_month', 'driver_uuid' => 'driver-cash-1', 'status' => 'confirmed', 'amount_expected' => 400, 'confirmed_at' => '2026-10-01 09:00:00']);
    foreach ([$confirmed, $short, $over] as $handover) {
        $service->handoverChanged($handover);
    }
    // The questioned hand-in had been posted, then reversed.
    $disputed->status = 'confirmed';
    $service->handoverChanged($disputed);
    $disputed->status = 'disputed';
    $disputed->save();
    $service->handoverChanged($disputed);

    $summary = $service->summary(DRIVER_CASH_COMPANY, 'week');

    expect($summary['available'])->toBeTrue()
        ->and($summary['period'])->toBe(['name' => 'week', 'from' => '2026-11-15T16:00:00.000000Z', 'to' => '2026-11-22T15:59:59.999999Z'])
        ->and($summary['currency'])->toBe('MNT')
        ->and($summary['settings']['limit'])->toBe(5000)
        ->and($summary['figures'])->toBe([
            'held'        => ['amount' => 7000, 'drivers' => 1, 'orders' => 2],
            'waiting'     => ['amount' => 1000, 'count' => 1],
            'handed_in'   => ['amount' => 5700, 'count' => 3, 'revenue' => 5500, 'invoiced' => 500],
            'differences' => ['amount' => -300, 'short' => 1, 'over' => 1, 'questioned' => 1],
        ])
        ->and($summary['drivers'])->toBe([[
            'id'          => 'driver_driver-cash-1',
            'name'        => 'Bat Erdene',
            'orders'      => 1,
            'currency'    => 'MNT',
            'holding'     => 7000,
            'held'        => 6000,
            'waiting'     => 1000,
            'since'       => '2026-11-18T01:00:00.000000Z',
            'limit_state' => 'over',
        ]])
        ->and(collect($summary['handins'])->pluck('id')->all())->toBe(['handover_disputed', 'handover_waiting', 'handover_over', 'handover_confirmed', 'handover_short'])
        ->and($service->driversOverLimit(DRIVER_CASH_COMPANY))->toBe(['driver-cash-1']);

    $handins        = collect($summary['handins'])->keyBy('id');
    $confirmedEntry = $service->handinJournals($confirmed->uuid)->first();
    expect($handins['handover_confirmed'])->toBe([
        'id'              => 'handover_confirmed',
        'status'          => 'confirmed',
        'method'          => 'code',
        'currency'        => 'MNT',
        'amount_expected' => 2000,
        'amount_counted'  => null,
        'difference'      => null,
        'orders'          => 1,
        'driver'          => ['id' => 'driver_driver-cash-1', 'name' => 'Bat Erdene'],
        'received_by'     => 'Desk',
        'handed_at'       => $confirmed->created_at->toISOString(),
        'confirmed_at'    => '2026-11-17T09:00:00.000000Z',
        'journal'         => ['id' => $confirmedEntry->public_id, 'number' => $confirmedEntry->number, 'reversed' => false],
    ])
        ->and($handins['handover_short']['amount_counted'])->toBe(2500)
        ->and($handins['handover_short']['difference'])->toBe(-500)
        ->and($handins['handover_over']['driver'])->toBeNull()
        ->and($handins['handover_disputed']['journal']['reversed'])->toBeTrue()
        ->and($handins['handover_waiting']['journal'])->toBeNull()
        ->and($handins['handover_waiting']['handed_at'])->toBe('2026-11-18T08:00:00.000000Z')
        ->and($handins['handover_waiting']['confirmed_at'])->toBeNull();
});

test('the driver cash periods follow the organisation time zone and fall back to the server clock', function () {
    $service = driverCashService();
    $period  = fn (string $name) => $service->summary(DRIVER_CASH_COMPANY, $name)['period'];

    expect($period('today'))->toBe(['name' => 'today', 'from' => '2026-11-18T00:00:00.000000Z', 'to' => '2026-11-18T23:59:59.999999Z'])
        ->and($period('last_week'))->toBe(['name' => 'last_week', 'from' => '2026-11-09T00:00:00.000000Z', 'to' => '2026-11-15T23:59:59.999999Z'])
        ->and($period('month'))->toBe(['name' => 'month', 'from' => '2026-11-01T00:00:00.000000Z', 'to' => '2026-11-30T23:59:59.999999Z']);

    Capsule::table('companies')->where('uuid', DRIVER_CASH_COMPANY)->update(['timezone' => 'Not/AZone']);
    $empty = $service->summary(DRIVER_CASH_COMPANY, 'anything');

    expect($empty['period'])->toBe(['name' => 'anything', 'from' => '2026-11-16T00:00:00.000000Z', 'to' => '2026-11-22T23:59:59.999999Z'])
        ->and($empty['currency'])->toBe('MNT')
        ->and($empty['drivers'])->toBe([])
        ->and($empty['handins'])->toBe([])
        ->and($empty['figures']['held'])->toBe(['amount' => 0, 'drivers' => 0, 'orders' => 0]);
});
