<?php

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Console\Commands\PruneSyncLogs;
use Fleetbase\Ledger\Accounting\Console\Commands\PullPayments;
use Fleetbase\Ledger\Accounting\Console\Commands\RefreshReference;
use Fleetbase\Ledger\Accounting\Console\Commands\RefreshTokens;
use Fleetbase\Ledger\Accounting\Console\Commands\SweepSyncQueue;
use Fleetbase\Ledger\Accounting\Listeners\NoteRefundOnSyncedInvoice;
use Fleetbase\Ledger\Accounting\Listeners\QueueAccountingSync;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Console\Commands\BackfillTransactionDirection;
use Fleetbase\Ledger\Console\Commands\ProvisionLedgerDefaults;
use Fleetbase\Ledger\Console\Commands\RepairRevenueLifecycle;
use Fleetbase\Ledger\Console\Commands\SendInvoiceReminders;
use Fleetbase\Ledger\Console\Commands\TalerSandboxE2E;
use Fleetbase\Ledger\Console\Commands\UpdateOverdueInvoices;
use Fleetbase\Ledger\Console\Commands\VerifyTalerRefunds;
use Fleetbase\Ledger\Console\Commands\VerifyTalerSettlements;
use Fleetbase\Ledger\Events\PaymentFailed;
use Fleetbase\Ledger\Events\PaymentSucceeded;
use Fleetbase\Ledger\Events\RefundProcessed;
use Fleetbase\Ledger\Listeners\HandleFailedPayment;
use Fleetbase\Ledger\Listeners\HandleProcessedRefund;
use Fleetbase\Ledger\Listeners\HandleSuccessfulPayment;
use Fleetbase\Ledger\Listeners\PostCashHandover;
use Fleetbase\Ledger\Listeners\PostDriverCashCollected;
use Fleetbase\Ledger\Listeners\RefreshDriverCashLimit;
use Fleetbase\Ledger\Listeners\SendInvoiceLifecycleWebhook;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Ledger\Notifications\DriverCashLimitReached;
use Fleetbase\Ledger\PaymentGatewayManager;
use Fleetbase\Ledger\Providers\LedgerServiceProvider;
use Fleetbase\Ledger\Services\DriverCashService;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Services\LedgerService;
use Fleetbase\Ledger\Services\PaymentService;
use Fleetbase\Ledger\Services\RevenueLifecycleService;
use Fleetbase\Ledger\Services\TalerRefundVerificationService;
use Fleetbase\Ledger\Services\WalletService;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Services\TemplateRenderService;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

final class LedgerEventDispatcherSpy
{
    public array $listeners = [];
    public array $all       = [];

    public function listen($events, $listener = null): void
    {
        $this->all[]              = [$events, $listener];
        $this->listeners[$events] = $this->listeners[$events] ?? $listener;
    }
}

final class LedgerScheduleTaskSpy
{
    public array $calls = [];

    public function everyFifteenMinutes(): self
    {
        $this->calls[] = ['everyFifteenMinutes'];

        return $this;
    }

    public function everyMinute(): self
    {
        $this->calls[] = ['everyMinute'];

        return $this;
    }

    public function dailyAt(string $time): self
    {
        $this->calls[] = ['dailyAt', $time];

        return $this;
    }

    public function daily(): self
    {
        $this->calls[] = ['daily'];

        return $this;
    }

    public function name(string $name): self
    {
        $this->calls[] = ['name', $name];

        return $this;
    }

    public function withoutOverlapping(): self
    {
        $this->calls[] = ['withoutOverlapping'];

        return $this;
    }
}

final class LedgerScheduleSpy
{
    public array $commands = [];
    public LedgerScheduleTaskSpy $task;

    public function __construct()
    {
        $this->task = new LedgerScheduleTaskSpy();
    }

    public function command(string $command): LedgerScheduleTaskSpy
    {
        $this->commands[] = $command;

        return $this->task;
    }
}

class LedgerServiceProviderProbe extends LedgerServiceProvider
{
    public array $providerCalls  = [];
    public array $commandClasses = [];
    public LedgerScheduleSpy $schedule;

    public function __construct($app)
    {
        parent::__construct($app);
        $this->schedule = new LedgerScheduleSpy();
    }

    public function registerObservers(): void
    {
        $this->providerCalls[] = ['observers'];
    }

    public function registerExpansionsFrom($from = null, $namespace = null): void
    {
        $this->providerCalls[] = ['expansions', $from];
    }

    protected function loadRoutesFrom($path)
    {
        $this->providerCalls[] = ['routes', $path];
    }

    protected function loadMigrationsFrom($paths)
    {
        $this->providerCalls[] = ['migrations', $paths];
    }

    protected function loadViewsFrom($path, $namespace)
    {
        $this->providerCalls[] = ['views', $path, $namespace];
    }

    public function commands($commands)
    {
        $this->commandClasses = $commands;
    }

    public function scheduleCommands(?callable $callback = null): void
    {
        if ($callback) {
            $callback($this->schedule);
        }
    }
}

/** A Fleet-Ops driver search that takes filters, as newer Fleet-Ops releases have it. */
final class LedgerDriverMatchingSpy
{
    public static array $filters = [];

    public static function addFilter(string $name, callable $filter): void
    {
        static::$filters[$name] = $filter;
    }
}

final class LedgerServiceProviderWithDriverMatching extends LedgerServiceProviderProbe
{
    protected const DRIVER_MATCHING_CLASS = LedgerDriverMatchingSpy::class;
}

/** Driver cash as the driver search filter sees it. */
final class LedgerDriverCashFilterService extends DriverCashService
{
    public bool $stopOffers = true;
    public array $over      = ['driver-over'];

    public function __construct()
    {
    }

    public function settings(string $companyUuid): array
    {
        return array_merge(static::DEFAULT_SETTINGS, ['stop_cod_offers' => $this->stopOffers]);
    }

    public function driversOverLimit(string $companyUuid): array
    {
        return $this->over;
    }
}

/** The drivers query a filter narrows. */
final class LedgerDriverQuerySpy
{
    public array $whereNotIn = [];

    public function getModel(): object
    {
        return new class {
            public function getTable(): string
            {
                return 'drivers';
            }
        };
    }

    public function whereNotIn(string $column, array $values): self
    {
        $this->whereNotIn[] = [$column, $values];

        return $this;
    }
}

function ledgerDriverCashOrder(int $codAmount): object
{
    return new class($codAmount) {
        public string $company_uuid = 'company-1';
        public object $payload;

        public function __construct(int $codAmount)
        {
            $this->payload = (object) ['cod_amount' => $codAmount, 'cod_payment_method' => 'cash'];
        }

        public function relationLoaded(string $relation): bool
        {
            return true;
        }
    };
}

function ledgerProvider(): array
{
    $app    = Container::getInstance();
    $events = new LedgerEventDispatcherSpy();
    $app->instance('events', $events);
    Facade::clearResolvedInstance('events');

    return [new LedgerServiceProviderProbe($app), $app, $events];
}

test('Ledger service provider registers singleton accounting and gateway dependencies', function () {
    [$provider, $app] = ledgerProvider();

    $provider->register();

    expect($app->registeredProviders)->toContain(CoreServiceProvider::class)
        ->and($app->bound(LedgerService::class))->toBeTrue()
        ->and($app->bound(WalletService::class))->toBeTrue()
        ->and($app->bound(InvoiceService::class))->toBeTrue()
        ->and($app->bound(RevenueLifecycleService::class))->toBeTrue()
        ->and($app->bound(TalerRefundVerificationService::class))->toBeTrue()
        ->and($app->bound(DriverCashService::class))->toBeTrue()
        ->and($app->bound(PaymentGatewayManager::class))->toBeTrue()
        ->and($app->isAlias('ledger.gateway'))->toBeTrue()
        ->and($app->bound(PaymentService::class))->toBeTrue()
        ->and($app->make(PaymentGatewayManager::class))->toBeInstanceOf(PaymentGatewayManager::class)
        ->and($app->make(PaymentService::class))->toBeInstanceOf(PaymentService::class);
});

test('Ledger service provider binds the accounting sync core so an extension can add its provider', function () {
    [$provider, $app] = ledgerProvider();
    foreach ([AccountingProviderRegistry::class, SyncQueue::class, ConnectionManager::class] as $abstract) {
        $app->forgetInstance($abstract);
    }

    $provider->register();
    // What an extension's own service provider does, whichever of the two loads first.
    $app->afterResolving(AccountingProviderRegistry::class, function (AccountingProviderRegistry $registry) {
        $registry->register('fakebooks', Fleetbase\Ledger\Tests\Accounting\FakeAccountingProvider::class);
    });

    $registry = $app->make(AccountingProviderRegistry::class);

    expect($registry->keys())->toBe(['fakebooks'])
        ->and($registry->get('fakebooks')->label())->toBe('Fakebooks')
        ->and($app->make(AccountingProviderRegistry::class))->toBe($registry)
        ->and($app->make(SyncQueue::class))->toBe($app->make(SyncQueue::class))
        ->and($app->make(ConnectionManager::class))->toBe($app->make(ConnectionManager::class));

    foreach ([AccountingProviderRegistry::class, SyncQueue::class, ConnectionManager::class] as $abstract) {
        $app->forgetInstance($abstract);
    }
});

test('Ledger service provider boots package assets events template schema commands and schedule', function () {
    [$provider, $app, $events] = ledgerProvider();
    // Another package's webhook events are kept, and booting twice lists Ledger's once.
    config()->set('api.events', ['order.created', 'invoice.created']);

    $provider->boot();

    expect($provider->providerCalls)->toContain(
        ['observers'],
        ['expansions', dirname(__DIR__, 2) . '/src/Providers/../Expansions'],
        ['routes', dirname(__DIR__, 2) . '/src/Providers/../routes.php'],
        ['migrations', dirname(__DIR__, 2) . '/src/Providers/../../migrations'],
        ['views', dirname(__DIR__, 2) . '/src/Providers/../../resources/views', 'ledger'],
    )
        ->and($events->listeners)->toBe([
            PaymentSucceeded::class                               => HandleSuccessfulPayment::class,
            Fleetbase\Ledger\Events\InvoicePaid::class            => Fleetbase\Ledger\Listeners\SettleOrderTransaction::class,
            PaymentFailed::class                                  => HandleFailedPayment::class,
            RefundProcessed::class                                => HandleProcessedRefund::class,
            Fleetbase\Ledger\Events\InvoiceSent::class            => SendInvoiceLifecycleWebhook::class,
            Fleetbase\Ledger\Events\InvoiceVoided::class          => SendInvoiceLifecycleWebhook::class,
            Fleetbase\Ledger\Events\InvoicePaymentRecorded::class => SendInvoiceLifecycleWebhook::class,
            Fleetbase\Ledger\Events\InvoiceSaved::class           => QueueAccountingSync::class,
            'Fleetbase\\FleetOps\\Events\\CashCollected'          => PostDriverCashCollected::class,
            'Fleetbase\\FleetOps\\Events\\CashHandoverSaved'      => PostCashHandover::class,
            'Fleetbase\\FleetOps\\Events\\OrderCompleted'         => RefreshDriverCashLimit::class,
        ])
        ->and($events->all)->toContain([Fleetbase\Ledger\Events\InvoicePaid::class, SendInvoiceLifecycleWebhook::class])
        // Accounting sync hears the invoice moments beside the webhooks, and refunds beside the refund handler.
        ->and($events->all)->toContain(
            [Fleetbase\Ledger\Events\InvoiceSent::class, QueueAccountingSync::class],
            [Fleetbase\Ledger\Events\InvoiceSaved::class, QueueAccountingSync::class],
            [Fleetbase\Ledger\Events\InvoiceVoided::class, QueueAccountingSync::class],
            [Fleetbase\Ledger\Events\InvoicePaymentRecorded::class, QueueAccountingSync::class],
            [RefundProcessed::class, NoteRefundOnSyncedInvoice::class],
        )
        ->and(NotificationRegistry::findNotificationRegistrationByDefinition(AccountingSyncNeedsAttention::class))->toMatchArray([
            'definition' => AccountingSyncNeedsAttention::class,
            'name'       => 'Accounting Sync Needs Attention',
            'package'    => 'ledger',
        ])
        ->and(config('api.events'))->toBe(['order.created', 'invoice.created', 'invoice.updated', 'invoice.deleted', 'invoice.sent', 'invoice.paid', 'invoice.voided', 'invoice.payment_recorded'])
        ->and($provider->commandClasses)->toBe([
            ProvisionLedgerDefaults::class,
            BackfillTransactionDirection::class,
            UpdateOverdueInvoices::class,
            SendInvoiceReminders::class,
            RepairRevenueLifecycle::class,
            VerifyTalerSettlements::class,
            VerifyTalerRefunds::class,
            TalerSandboxE2E::class,
            SweepSyncQueue::class,
            PullPayments::class,
            RefreshReference::class,
            RefreshTokens::class,
            PruneSyncLogs::class,
        ])
        ->and($provider->schedule->commands)->toBe([
            'ledger:send-invoice-reminders',
            'ledger:taler:verify-refunds',
            'ledger:accounting:sweep',
            'ledger:accounting:pull-payments',
            'ledger:accounting:refresh-reference',
            'ledger:accounting:refresh-tokens',
            'ledger:accounting:prune-logs',
        ])
        ->and($provider->schedule->task->calls)->toBe([
            ['dailyAt', '09:00'],
            ['name', 'ledger-send-invoice-reminders'],
            ['withoutOverlapping'],
            ['everyFifteenMinutes'],
            ['name', 'ledger-taler-verify-refunds'],
            ['withoutOverlapping'],
            ['everyMinute'],
            ['name', 'ledger-accounting-sweep'],
            ['withoutOverlapping'],
            ['everyFifteenMinutes'],
            ['name', 'ledger-accounting-pull-payments'],
            ['withoutOverlapping'],
            ['daily'],
            ['name', 'ledger-accounting-refresh-reference'],
            ['withoutOverlapping'],
            ['daily'],
            ['name', 'ledger-accounting-refresh-tokens'],
            ['withoutOverlapping'],
            ['daily'],
            ['name', 'ledger-accounting-prune-logs'],
            ['withoutOverlapping'],
        ]);

    $property = new ReflectionProperty(TemplateRenderService::class, 'contextTypes');
    $property->setAccessible(true);
    $contexts = $property->getValue();

    expect($contexts)->toHaveKey('invoice')
        ->and($contexts['invoice']['model'])->toBe(Fleetbase\Ledger\Models\Invoice::class)
        ->and($contexts['invoice']['variables'])->toHaveCount(30)
        ->and(array_column($contexts['invoice']['variables'], 'path'))
        ->toContain('invoice.number', 'transaction.reference', 'account.balance', 'wallet.formatted_balance');
});

test('Ledger service provider registers driver cash notifications and keeps cash-on-delivery orders from drivers over the limit', function () {
    $app = Container::getInstance();
    $app->instance('events', new LedgerEventDispatcherSpy());
    Facade::clearResolvedInstance('events');
    $driverCash = new LedgerDriverCashFilterService();
    $app->instance(DriverCashService::class, $driverCash);
    LedgerDriverMatchingSpy::$filters = [];

    (new LedgerServiceProviderWithDriverMatching($app))->boot();
    $filter = LedgerDriverMatchingSpy::$filters['ledger.driver-cash-limit'];

    $narrowed = new LedgerDriverQuerySpy();
    $filter($narrowed, ledgerDriverCashOrder(5000));
    $cardOrder = new LedgerDriverQuerySpy();
    $filter($cardOrder, ledgerDriverCashOrder(0));
    $driverCash->over = [];
    $nobodyOver       = new LedgerDriverQuerySpy();
    $filter($nobodyOver, ledgerDriverCashOrder(5000));
    $driverCash->stopOffers = false;
    $driverCash->over       = ['driver-over'];
    $offersKept             = new LedgerDriverQuerySpy();
    $filter($offersKept, ledgerDriverCashOrder(5000));

    expect(array_keys(LedgerDriverMatchingSpy::$filters))->toBe(['ledger.driver-cash-limit'])
        ->and(NotificationRegistry::findNotificationRegistrationByDefinition(DriverCashLimitReached::class))->toMatchArray([
            'definition' => DriverCashLimitReached::class,
            'name'       => 'Driver Over Cash Limit',
            'package'    => 'ledger',
        ])
        ->and($narrowed->whereNotIn)->toBe([['drivers.uuid', ['driver-over']]])
        ->and($cardOrder->whereNotIn)->toBe([])
        ->and($nobodyOver->whereNotIn)->toBe([])
        ->and($offersKept->whereNotIn)->toBe([]);

    $app->forgetInstance(DriverCashService::class);
});
