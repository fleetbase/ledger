<?php

namespace Fleetbase\Ledger\Providers;

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Listeners\NoteRefundOnSyncedInvoice;
use Fleetbase\Ledger\Accounting\Listeners\QueueAccountingSync;
use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceVoided;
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
use Fleetbase\Ledger\Listeners\SettleOrderTransaction;
use Fleetbase\Ledger\Notifications\AccountingSyncNeedsAttention;
use Fleetbase\Ledger\Notifications\DriverCashLimitReached;
use Fleetbase\Ledger\PaymentGatewayManager;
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
use Illuminate\Support\Facades\Event;

if (!class_exists(CoreServiceProvider::class)) {
    throw new \Exception('Ledger cannot be loaded without `fleetbase/core-api` installed!');
}

/**
 * LedgerServiceProvider.
 *
 * Registers all Ledger services, the payment gateway manager,
 * event-listener bindings, and bootstraps routes and migrations.
 */
class LedgerServiceProvider extends CoreServiceProvider
{
    /**
     * The observers registered with the service provider.
     *
     * @var array
     */
    public $observers = [
        \Fleetbase\Ledger\Models\Invoice::class => \Fleetbase\Ledger\Observers\InvoiceObserver::class,
        \Fleetbase\Models\Company::class        => \Fleetbase\Ledger\Observers\CompanyObserver::class,
        \Fleetbase\Models\User::class           => \Fleetbase\Ledger\Observers\UserObserver::class,
        // Optional integrations — silently skipped when the package is not installed.
        // CoreServiceProvider::registerObservers() guards each entry with Utils::classExists().
        'Fleetbase\\FleetOps\\Models\\PurchaseRate' => \Fleetbase\Ledger\Observers\PurchaseRateObserver::class,
        'Fleetbase\\FleetOps\\Models\\Order'        => \Fleetbase\Ledger\Observers\OrderAccountingObserver::class,
    ];

    /**
     * Fleet-Ops' driver search, which Ledger adds the driver cash limit filter to when it takes filters.
     */
    protected const DRIVER_MATCHING_CLASS = 'Fleetbase\\FleetOps\\Support\\DriverMatching';

    /**
     * Register any application services.
     *
     * Within the register method, you should only bind things into the
     * service container. You should never attempt to register any event
     * listeners, routes, or any other piece of functionality within the
     * register method.
     *
     * More information on this can be found in the Laravel documentation:
     * https://laravel.com/docs/8.x/providers
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(CoreServiceProvider::class);

        // Core accounting services
        $this->app->singleton(LedgerService::class);
        $this->app->singleton(WalletService::class);
        $this->app->singleton(InvoiceService::class);
        $this->app->singleton(RevenueLifecycleService::class);
        $this->app->singleton(TalerRefundVerificationService::class);
        $this->app->singleton(DriverCashService::class);
        $this->app->singleton(\Fleetbase\Ledger\Services\CreditNoteService::class);

        // Payment gateway system
        // The PaymentGatewayManager is bound as a singleton and also aliased
        // as 'ledger.gateway' for convenient facade-style access.
        $this->app->singleton(PaymentGatewayManager::class, function ($app) {
            return new PaymentGatewayManager($app);
        });

        $this->app->alias(PaymentGatewayManager::class, 'ledger.gateway');

        // PaymentService depends on PaymentGatewayManager
        $this->app->singleton(PaymentService::class, function ($app) {
            return new PaymentService($app->make(PaymentGatewayManager::class));
        });

        // Accounting sync. The registry is a singleton so an extension can add its provider with
        // `afterResolving(AccountingProviderRegistry::class, ...)` whatever order packages load in.
        $this->app->singleton(AccountingProviderRegistry::class, function ($app) {
            return new AccountingProviderRegistry($app);
        });
        $this->app->singleton(SyncQueue::class);
        $this->app->singleton(ConnectionManager::class);
    }

    /**
     * Bootstrap any package services.
     *
     * @return void
     *
     * @throws \Exception if the `fleetbase/core-api` package is not installed
     */
    public function boot()
    {
        \Fleetbase\Ledger\Support\LedgerMailPreviews::register();
        $this->registerObservers();
        $this->registerExpansionsFrom(__DIR__ . '/../Expansions');
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'ledger');

        // Register event-listener bindings for the payment gateway system
        $this->registerPaymentEvents();

        // Invoice moments other systems subscribe to: webhooks and socket channels.
        $this->registerInvoiceWebhooks();

        // Invoices and payments on their way to a connected accounting system.
        $this->registerAccountingSync();

        // Order configs can send an order's invoice from one of their triggers.
        $this->registerOrderConfigActions();

        // Cash on delivery drivers hold, and their hand-ins at the depot, in the books.
        if (DriverCashService::available()) {
            $this->registerDriverCash();
        }

        // Pallet, when it is installed: its sales orders are invoiced, and its returns credited, here.
        \Fleetbase\Ledger\Support\Pallet\Extension::register();

        // Register the ledger-invoice context type with the template builder so
        // the frontend variable picker knows which variables are available when
        // designing invoice templates. The TemplateRenderService also uses this
        // registry at render time to resolve {namespace.field} placeholders.
        $this->registerInvoiceTemplateContext();

        // Register Artisan commands
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Fleetbase\Ledger\Console\Commands\ProvisionLedgerDefaults::class,
                \Fleetbase\Ledger\Console\Commands\BackfillTransactionDirection::class,
                \Fleetbase\Ledger\Console\Commands\UpdateOverdueInvoices::class,
                \Fleetbase\Ledger\Console\Commands\SendInvoiceReminders::class,
                \Fleetbase\Ledger\Console\Commands\RepairRevenueLifecycle::class,
                \Fleetbase\Ledger\Console\Commands\VerifyTalerSettlements::class,
                \Fleetbase\Ledger\Console\Commands\VerifyTalerRefunds::class,
                \Fleetbase\Ledger\Console\Commands\TalerSandboxE2E::class,
                \Fleetbase\Ledger\Accounting\Console\Commands\SweepSyncQueue::class,
                \Fleetbase\Ledger\Accounting\Console\Commands\PullPayments::class,
                \Fleetbase\Ledger\Accounting\Console\Commands\RefreshReference::class,
                \Fleetbase\Ledger\Accounting\Console\Commands\RefreshTokens::class,
                \Fleetbase\Ledger\Accounting\Console\Commands\PruneSyncLogs::class,
            ]);

            $this->scheduleCommands(function ($schedule) {
                $schedule->command('ledger:send-invoice-reminders')
                    ->dailyAt('09:00')
                    ->name('ledger-send-invoice-reminders')
                    ->withoutOverlapping();
                $schedule->command('ledger:taler:verify-refunds')
                    ->everyFifteenMinutes()
                    ->name('ledger-taler-verify-refunds')
                    ->withoutOverlapping();

                // Accounting sync: the queue's table is the source of truth, so the sweep is what
                // sends a row whose queue message was lost.
                $schedule->command('ledger:accounting:sweep')
                    ->everyMinute()
                    ->name('ledger-accounting-sweep')
                    ->withoutOverlapping();
                $schedule->command('ledger:accounting:pull-payments')
                    ->everyFifteenMinutes()
                    ->name('ledger-accounting-pull-payments')
                    ->withoutOverlapping();
                $schedule->command('ledger:accounting:refresh-reference')
                    ->daily()
                    ->name('ledger-accounting-refresh-reference')
                    ->withoutOverlapping();
                $schedule->command('ledger:accounting:refresh-tokens')
                    ->daily()
                    ->name('ledger-accounting-refresh-tokens')
                    ->withoutOverlapping();
                $schedule->command('ledger:accounting:prune-logs')
                    ->daily()
                    ->name('ledger-accounting-prune-logs')
                    ->withoutOverlapping();
            });
        }
    }

    /**
     * Driver cash, when Fleet-Ops is installed: Ledger listens to Fleet-Ops' cash events and
     * posts them (DriverCashService), tells dispatch when a driver goes over the cash limit,
     * and keeps cash-on-delivery orders from drivers over it when the organisation asks.
     * Fleet-Ops fires the events either way; without Ledger nothing listens.
     */
    private function registerDriverCash(): void
    {
        Event::listen('Fleetbase\\FleetOps\\Events\\CashCollected', PostDriverCashCollected::class);
        Event::listen('Fleetbase\\FleetOps\\Events\\CashHandoverSaved', PostCashHandover::class);
        Event::listen('Fleetbase\\FleetOps\\Events\\OrderCompleted', RefreshDriverCashLimit::class);

        if (class_exists(NotificationRegistry::class)) {
            NotificationRegistry::register([DriverCashLimitReached::class]);
        }

        $matching = static::DRIVER_MATCHING_CLASS;
        if (class_exists($matching) && method_exists($matching, 'addFilter')) {
            $matching::addFilter('ledger.driver-cash-limit', function ($query, $order) {
                $driverCash = app(DriverCashService::class);
                if (!$driverCash->settings($order->company_uuid)['stop_cod_offers']) {
                    return;
                }
                $over = $driverCash->driversOverLimit($order->company_uuid);
                if ($over && DriverCashService::isCashOnDelivery($order)) {
                    $query->whereNotIn($query->getModel()->getTable() . '.uuid', $over);
                }
            });
        }
    }

    /**
     * Accounting sync: queue an invoice's moments for every accounting system its company is
     * connected to, note refunds (which are not synced) in the sync log, and offer the
     * "needs attention" notification in the console's notification settings.
     *
     * Nothing happens until an extension registers a provider and a company connects it.
     */
    private function registerAccountingSync(): void
    {
        foreach (QueueAccountingSync::EVENTS as $event) {
            Event::listen($event, QueueAccountingSync::class);
        }
        Event::listen(RefundProcessed::class, NoteRefundOnSyncedInvoice::class);

        if (class_exists(NotificationRegistry::class)) {
            NotificationRegistry::register([AccountingSyncNeedsAttention::class]);
        }
    }

    /**
     * Send an invoice's sent, paid, voided and payment-recorded moments to webhook endpoints,
     * and list every invoice event in core's catalogue so an endpoint can subscribe to them.
     *
     * The catalogue is appended to here rather than merged from a config file: `mergeConfigFrom`
     * keeps only the first package's `api.events` list.
     */
    private function registerInvoiceWebhooks(): void
    {
        foreach ([InvoiceSent::class, InvoicePaid::class, InvoiceVoided::class, InvoicePaymentRecorded::class] as $event) {
            Event::listen($event, SendInvoiceLifecycleWebhook::class);
        }

        $config = $this->app->make('config');
        $config->set('api.events', array_values(array_unique(array_merge((array) $config->get('api.events', []), SendInvoiceLifecycleWebhook::catalogue()))));
    }

    /**
     * Add Ledger's actions to Fleet-Ops order config triggers, when Fleet-Ops has them.
     */
    private function registerOrderConfigActions(): void
    {
        $registry = 'Fleetbase\\FleetOps\\Support\\OrderConfig\\OrderConfigActions';
        if (interface_exists('Fleetbase\\FleetOps\\Contracts\\OrderConfigAction') && class_exists($registry)) {
            $registry::register(\Fleetbase\Ledger\OrderConfig\SendInvoice::class);
        }
    }

    /**
     * Register all payment-related event-listener pairs.
     *
     * All listeners implement ShouldQueue and will be processed
     * asynchronously by the queue worker.
     */
    private function registerPaymentEvents(): void
    {
        Event::listen(PaymentSucceeded::class, HandleSuccessfulPayment::class);
        Event::listen(InvoicePaid::class, SettleOrderTransaction::class);
        Event::listen(PaymentFailed::class, HandleFailedPayment::class);
        Event::listen(RefundProcessed::class, HandleProcessedRefund::class);
    }

    /**
     * Register the 'ledger-invoice' context type with the core TemplateRenderService.
     *
     * This makes the context type available in:
     *   - GET /templates/context-schemas  (frontend variable picker)
     *   - Template rendering              (variable substitution at PDF/HTML generation time)
     *
     * Variables follow the convention: {namespace.field}
     * e.g. {invoice.number}, {transaction.reference}, {wallet.formatted_balance}
     */
    private function registerInvoiceTemplateContext(): void
    {
        // Guard: only register if the TemplateRenderService class exists.
        // This allows the Ledger package to be installed independently of the
        // template-builder-system branch of core-api.
        if (!class_exists(TemplateRenderService::class) || !method_exists(TemplateRenderService::class, 'registerContextType')) {
            // Core API is a required dependency and the supported core version
            // always provides this method; retain the guard for partial installs.
            // @codeCoverageIgnoreStart
            return;
            // @codeCoverageIgnoreEnd
        }

        // IMPORTANT: The slug here MUST match the variable namespace used in template
        // variable paths (e.g. {invoice.number}).  The TemplateRenderService uses
        // $template->context_type as the top-level key in the context array, so
        // 'ledger-invoice' would require paths like {ledger-invoice.number} which
        // is invalid.  Use 'invoice' so {invoice.number} resolves correctly.
        TemplateRenderService::registerContextType('invoice', [
            'label'       => 'Invoice',
            'description' => 'Variables available when rendering a Ledger invoice template.',
            'model'       => \Fleetbase\Ledger\Models\Invoice::class,
            'variables'   => [
                // ── Invoice ──────────────────────────────────────────────────
                ['name' => 'number',       'path' => 'invoice.number',       'type' => 'string',   'description' => 'Invoice number'],
                ['name' => 'date',         'path' => 'invoice.date',         'type' => 'date',     'description' => 'Invoice date'],
                ['name' => 'due_date',     'path' => 'invoice.due_date',     'type' => 'date',     'description' => 'Payment due date'],
                ['name' => 'status',       'path' => 'invoice.status',       'type' => 'string',   'description' => 'Invoice status (draft, sent, paid, overdue, etc.)'],
                ['name' => 'currency',     'path' => 'invoice.currency',     'type' => 'string',   'description' => 'ISO 4217 currency code'],
                ['name' => 'subtotal',     'path' => 'invoice.subtotal',     'type' => 'currency', 'description' => 'Subtotal before tax'],
                ['name' => 'tax',          'path' => 'invoice.tax',          'type' => 'currency', 'description' => 'Total tax amount'],
                ['name' => 'total_amount', 'path' => 'invoice.total_amount', 'type' => 'currency', 'description' => 'Total amount including tax'],
                ['name' => 'amount_paid',  'path' => 'invoice.amount_paid',  'type' => 'currency', 'description' => 'Amount already paid'],
                ['name' => 'balance',      'path' => 'invoice.balance',      'type' => 'currency', 'description' => 'Outstanding balance'],
                ['name' => 'notes',        'path' => 'invoice.notes',        'type' => 'string',   'description' => 'Invoice notes'],
                ['name' => 'terms',        'path' => 'invoice.terms',        'type' => 'string',   'description' => 'Payment terms'],

                // ── Transaction (linked to the invoice) ──────────────────────
                ['name' => 'transaction.reference',       'path' => 'transaction.reference',       'type' => 'string',   'description' => 'Transaction reference number'],
                ['name' => 'transaction.amount',          'path' => 'transaction.amount',          'type' => 'currency', 'description' => 'Transaction amount'],
                ['name' => 'transaction.currency',        'path' => 'transaction.currency',        'type' => 'string',   'description' => 'Transaction currency'],
                ['name' => 'transaction.status',          'path' => 'transaction.status',          'type' => 'string',   'description' => 'Transaction status'],
                ['name' => 'transaction.payment_method',  'path' => 'transaction.payment_method',  'type' => 'string',   'description' => 'Payment method used'],
                ['name' => 'transaction.settled_at',      'path' => 'transaction.settled_at',      'type' => 'datetime', 'description' => 'When the transaction was settled'],
                ['name' => 'transaction.notes',           'path' => 'transaction.notes',           'type' => 'string',   'description' => 'Transaction notes'],

                // ── Account ───────────────────────────────────────────────────
                ['name' => 'account.name',     'path' => 'account.name',     'type' => 'string',   'description' => 'Account name'],
                ['name' => 'account.code',     'path' => 'account.code',     'type' => 'string',   'description' => 'Account code'],
                ['name' => 'account.type',     'path' => 'account.type',     'type' => 'string',   'description' => 'Account type'],
                ['name' => 'account.balance',  'path' => 'account.balance',  'type' => 'currency', 'description' => 'Account balance'],
                ['name' => 'account.currency', 'path' => 'account.currency', 'type' => 'string',   'description' => 'Account currency'],
                ['name' => 'account.status',   'path' => 'account.status',   'type' => 'string',   'description' => 'Account status'],

                // ── Wallet ────────────────────────────────────────────────────
                ['name' => 'wallet.name',              'path' => 'wallet.name',              'type' => 'string',   'description' => 'Wallet name'],
                ['name' => 'wallet.balance',           'path' => 'wallet.balance',           'type' => 'currency', 'description' => 'Wallet balance (in smallest currency unit)'],
                ['name' => 'wallet.formatted_balance', 'path' => 'wallet.formatted_balance', 'type' => 'string',   'description' => 'Human-readable wallet balance with currency symbol'],
                ['name' => 'wallet.currency',          'path' => 'wallet.currency',          'type' => 'string',   'description' => 'Wallet currency'],
                ['name' => 'wallet.status',            'path' => 'wallet.status',            'type' => 'string',   'description' => 'Wallet status'],
            ],
        ]);
    }
}
