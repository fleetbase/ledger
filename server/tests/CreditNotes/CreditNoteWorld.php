<?php

namespace Fleetbase\Ledger\Tests\CreditNotes {
    use Fleetbase\Ledger\DTO\GatewayResponse;
    use Fleetbase\Ledger\DTO\PurchaseRequest;
    use Fleetbase\Ledger\DTO\RefundRequest;
    use Fleetbase\Ledger\Events\RefundProcessed;
    use Fleetbase\Ledger\Gateways\AbstractGatewayDriver;
    use Fleetbase\Ledger\Listeners\HandleProcessedRefund;
    use Fleetbase\Ledger\Models\Account;
    use Fleetbase\Ledger\Models\CreditNote;
    use Fleetbase\Ledger\Models\Gateway;
    use Fleetbase\Ledger\Models\GatewayTransaction;
    use Fleetbase\Ledger\Models\Invoice;
    use Fleetbase\Ledger\Models\InvoiceItem;
    use Fleetbase\Ledger\Models\Journal;
    use Fleetbase\Ledger\Observers\InvoiceObserver;
    use Fleetbase\Ledger\PaymentGatewayManager;
    use Fleetbase\Ledger\Services\CreditNoteService;
    use Fleetbase\Ledger\Services\InvoiceService;
    use Fleetbase\Ledger\Services\LedgerService;
    use Fleetbase\Ledger\Services\PaymentService;
    use Fleetbase\Ledger\Services\RevenueLifecycleService;
    use Fleetbase\Ledger\Support\Pallet\Extension;
    use Fleetbase\Models\User;
    use Fleetbase\TestSupport\EventRecorder;
    use Fleetbase\TestSupport\LoggerManager;
    use Illuminate\Container\Container;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Collection;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Support\Str;

    /** A gateway that refunds what it is asked to, refuses, or breaks. */
    class FakeGatewayDriver extends AbstractGatewayDriver
    {
        /** What it was asked to refund, in order. */
        public static array $refunds = [];

        /** Answer every refund with a refusal. */
        public static bool $refuses = false;

        /** Throw instead of answering (the gateway cannot be reached). */
        public static bool $breaks = false;

        /** More for the answer's `data` (a wallet link, for one). */
        public static array $data = [];

        public function getName(): string
        {
            return 'Fake';
        }

        public function getCode(): string
        {
            return 'fake';
        }

        public function getCapabilities(): array
        {
            return ['purchase', 'refund'];
        }

        public function getConfigSchema(): array
        {
            return [];
        }

        public function purchase(PurchaseRequest $request): GatewayResponse
        {
            throw new \RuntimeException('Not used.');
        }

        public function refund(RefundRequest $request): GatewayResponse
        {
            if (static::$breaks) {
                throw new \RuntimeException('The gateway did not answer.');
            }
            if (static::$refuses) {
                return GatewayResponse::failure(eventType: GatewayResponse::EVENT_REFUND_FAILED, message: 'The card was closed.');
            }
            static::$refunds[] = ['payment' => $request->gatewayTransactionId, 'amount' => $request->amount, 'credit_note' => $request->metadata['credit_note_uuid'] ?? null, 'kind' => $request->metadata['refund_kind'] ?? null];

            return GatewayResponse::success(gatewayTransactionId: $request->gatewayTransactionId, eventType: GatewayResponse::EVENT_REFUND_PROCESSED, amount: $request->amount, currency: $request->currency, data: static::$data);
        }
    }

    /**
     * Ledger's payment service, with the refund listener run the way the queue would run it: at
     * once (a `sync` queue) or later, when a test says the worker got to it.
     */
    class WorldPaymentService extends PaymentService
    {
        public function refund(string $gatewayIdentifier, RefundRequest $request): GatewayResponse
        {
            $response = parent::refund($gatewayIdentifier, $request);
            if (CreditNoteWorld::$isSync) {
                CreditNoteWorld::deliverRefunds();
            }

            return $response;
        }
    }

    /** Reversible stand-in for Laravel's encrypter, so encrypted casts work without an app key. */
    class WorldEncrypter
    {
        public function encrypt(mixed $value, bool $serialize = true): string
        {
            return 'enc:' . base64_encode(serialize($value));
        }

        public function decrypt(string $payload, bool $unserialize = true): mixed
        {
            return unserialize(base64_decode(substr($payload, 4)));
        }
    }

    /** What `auth()` returns in the test harness: the user a test is acting as, or nobody. */
    class WorldAuthGuard
    {
        public static bool $active = false;

        public static ?User $user = null;

        public function user(): ?User
        {
            return static::$active ? static::$user : null;
        }
    }

    /** A console user whose type and permissions a test chooses. */
    class WorldUser extends User
    {
        public array $allowed = [];

        /** Core asks the company user this; here the test says what the user holds. */
        public function doesntHavePermissions(Collection|array $permissions): bool
        {
            return collect($permissions)->pluck('name')->intersect($this->allowed)->isEmpty();
        }
    }

    /** A request whose rules a test can read back, the way the other controller tests take them. */
    class WorldRequest extends Request
    {
        public array $rules = [];

        public function validate(array $rules, ...$params)
        {
            $this->rules = $rules;

            return $this->all();
        }
    }

    /**
     * What the credit note tests stand on: a sqlite database built by Ledger's own migrations, the
     * real services wired the way the provider wires them, a gateway that keeps what it was asked
     * to refund, and the refund listener run when a test (or a `sync` queue) says so.
     */
    class CreditNoteWorld
    {
        public const COMPANY = 'company-credit-notes';

        public static Capsule $capsule;

        /** Whether the queue runs the refund listener at once. */
        public static bool $isSync = true;

        /** How many recorded events `deliverRefunds()` has gone through. */
        protected static int $delivered = 0;

        public static function boot(): void
        {
            $container  = Container::getInstance();
            $capsule    = new Capsule($container);
            $dispatcher = new Dispatcher($container);
            $database   = tempnam(sys_get_temp_dir(), 'ledger-credit-notes-');
            $capsule->setEventDispatcher($dispatcher);
            Model::setEventDispatcher($dispatcher);
            Model::clearBootedModels();
            Model::encryptUsing(new WorldEncrypter());
            $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'testing');
            $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'mysql');
            $capsule->setAsGlobal();
            $capsule->bootEloquent();
            $capsule->getDatabaseManager()->setDefaultConnection('testing');
            $container->instance('db', $capsule->getDatabaseManager());
            $container->bind('db.schema', fn () => $capsule->getConnection('testing')->getSchemaBuilder());
            Facade::clearResolvedInstance('db');
            Facade::clearResolvedInstance('db.schema');
            static::$capsule = $capsule;

            Carbon::setTestNow();
            EventRecorder::reset();
            LoggerManager::$records = [];
            Cache::flush();
            session(['company' => static::COMPANY, 'user' => null]);
            // Core's permission model asks which guard is the default.
            config()->set('auth.defaults.guard', 'sanctum');
            WorldAuthGuard::$active = false;
            WorldAuthGuard::$user   = null;
            // Core's model traits ask the container for the current request.
            $container->instance('request', Request::create('/'));

            static::schema();
            CreditNote::forgetReady();
            Extension::flush();

            static::$isSync             = true;
            static::$delivered          = 0;
            FakeGatewayDriver::$refunds = [];
            FakeGatewayDriver::$refuses = false;
            FakeGatewayDriver::$breaks  = false;
            FakeGatewayDriver::$data    = [];

            // what LedgerServiceProvider binds
            $ledger   = new LedgerService();
            $gateways = new PaymentGatewayManager($container);
            $gateways->extend('fake', fn () => new FakeGatewayDriver());
            $payments = new WorldPaymentService($gateways);
            $container->instance(LedgerService::class, $ledger);
            $container->instance(PaymentGatewayManager::class, $gateways);
            $container->instance(PaymentService::class, $payments);
            $container->instance(RevenueLifecycleService::class, new RevenueLifecycleService($ledger));
            $container->instance(InvoiceService::class, new InvoiceService($ledger));
            $container->instance(CreditNoteService::class, new CreditNoteService($ledger, $payments));
            Invoice::observe(InvoiceObserver::class);
        }

        /** Put back what `boot()` changed for the whole process. */
        public static function tearDown(): void
        {
            Carbon::setTestNow();
            WorldAuthGuard::$active = false;
            WorldAuthGuard::$user   = null;
            Model::encryptUsing(null);
            config()->set('auth.defaults.guard', null);
            session(['user' => null]);
            CreditNote::forgetReady();
            Extension::flush();

            $container = Container::getInstance();
            foreach (['request', LedgerService::class, PaymentGatewayManager::class, PaymentService::class, RevenueLifecycleService::class, InvoiceService::class, CreditNoteService::class] as $abstract) {
                $container->forgetInstance($abstract);
            }
        }

        public static function notes(): CreditNoteService
        {
            return Container::getInstance()->make(CreditNoteService::class);
        }

        public static function invoices(): InvoiceService
        {
            return Container::getInstance()->make(InvoiceService::class);
        }

        /**
         * An invoice made in Ledger, its revenue recognised and sent: `[description, quantity, unit price, tax rate]` a line.
         */
        public static function invoice(array $lines = [['Widget', 2, 1000, 0]], array $more = [], bool $isRecognised = true): Invoice
        {
            $invoice = Invoice::create($more + ['company_uuid' => static::COMPANY, 'customer_uuid' => (string) Str::uuid(), 'customer_type' => 'fleet-ops:contact', 'currency' => 'SGD', 'status' => 'draft', 'date' => now()]);
            foreach ($lines as [$description, $quantity, $price, $rate]) {
                InvoiceItem::create(['invoice_uuid' => $invoice->uuid, 'description' => $description, 'quantity' => $quantity, 'unit_price' => $price, 'amount' => $quantity * $price, 'tax_rate' => $rate, 'tax_amount' => (int) round($quantity * $price * $rate / 100)]);
            }
            $invoice->calculateTotals();
            $invoice->save();
            if ($isRecognised) {
                static::invoices()->recogniseRevenue($invoice);
            }
            $invoice->markAsSent();

            return $invoice->fresh('items');
        }

        /** A payment a gateway took for an invoice, the way a gateway's webhook leaves it. */
        public static function gatewayPayment(Invoice $invoice, int $amount, ?string $reference = null): Gateway
        {
            $reference ??= 'pay_' . Str::random(10);
            $gateway = Gateway::firstOrCreate(['company_uuid' => $invoice->company_uuid, 'driver' => 'fake'], ['name' => 'Fake Pay', 'status' => 'active', 'config' => [], 'is_sandbox' => true]);
            GatewayTransaction::create(['company_uuid' => $invoice->company_uuid, 'gateway_uuid' => $gateway->uuid, 'gateway_reference_id' => $reference, 'type' => 'purchase', 'event_type' => GatewayResponse::EVENT_PAYMENT_SUCCEEDED, 'amount' => $amount, 'currency' => $invoice->currency, 'status' => 'succeeded', 'raw_response' => ['invoice_uuid' => $invoice->uuid]]);
            static::invoices()->recordPayment($invoice, $amount, ['payment_method' => 'fake', 'reference' => $reference, 'origin' => 'gateway']);

            return $gateway;
        }

        /**
         * Run the refund listener for every refund a gateway processed since the last call, as the
         * queue worker would. Returns how many it ran.
         */
        public static function deliverRefunds(): int
        {
            $ran    = 0;
            $events = EventRecorder::$events;
            for ($at = static::$delivered; $at < count($events); $at++) {
                if ($events[$at] instanceof RefundProcessed) {
                    (new HandleProcessedRefund(Container::getInstance()->make(LedgerService::class)))->handle($events[$at]);
                    $ran++;
                }
            }
            static::$delivered = count(EventRecorder::$events);

            return $ran;
        }

        /** The events of one class recorded so far. */
        public static function events(string $class): array
        {
            return array_values(array_filter(EventRecorder::$events, fn ($event) => $event instanceof $class));
        }

        /** What the journals say, shortest form: `[type, debit code, credit code, amount]`. */
        public static function journals(?string $type = null, string $company = self::COMPANY): array
        {
            $codes = Account::where('company_uuid', $company)->pluck('code', 'uuid');

            return Journal::where('company_uuid', $company)->when($type, fn ($query) => $query->where('type', $type))->orderBy('id')->get()->map(fn ($journal) => [$journal->type, $codes[$journal->debit_account_uuid] ?? null, $codes[$journal->credit_account_uuid] ?? null, (int) $journal->amount])->all();
        }

        /** The balance of an account from its journals: debits less credits. */
        public static function balance(string $code, string $company = self::COMPANY): int
        {
            $uuid = Account::where('company_uuid', $company)->where('code', $code)->value('uuid');

            return (int) Journal::where('company_uuid', $company)->where('debit_account_uuid', $uuid)->sum('amount') - (int) Journal::where('company_uuid', $company)->where('credit_account_uuid', $uuid)->sum('amount');
        }

        /**
         * Act as a console user: an administrator, or a company user holding the permissions given.
         * Each permission named is installed, as a permission sync would. Null signs out.
         */
        public static function actAs(?string $type = 'admin', array $permissions = [], array $installed = []): ?WorldUser
        {
            WorldAuthGuard::$active = true;
            WorldAuthGuard::$user   = null;
            if ($type === null) {
                session(['user' => null]);

                return null;
            }

            $user = new WorldUser();
            $user->forceFill(['uuid' => (string) Str::uuid(), 'company_uuid' => static::COMPANY, 'name' => 'Pat Example', 'type' => $type]);
            $user->allowed = $permissions;
            foreach (array_merge($permissions, $installed) as $permission) {
                static::$capsule->table('permissions')->insertOrIgnore(['id' => (string) Str::uuid(), 'name' => $permission, 'guard_name' => 'sanctum']);
            }
            // Raw inserts fire no model events: retire core's worker copy of the permissions table.
            if (class_exists(\Fleetbase\Support\PermissionIndex::class)) {
                \Fleetbase\Support\PermissionIndex::flush();
            }
            session(['user' => $user->uuid]);

            return WorldAuthGuard::$user = $user;
        }

        /** Store a core setting of the test company. */
        public static function setting(string $key, mixed $value, string $company = self::COMPANY): void
        {
            static::$capsule->table('settings')->updateOrInsert(['key' => "company.{$company}.{$key}"], ['value' => json_encode($value)]);
        }

        public static function request(array $input = [], string $method = 'POST'): WorldRequest
        {
            return WorldRequest::create('/', $method, $input);
        }

        /** A JSON response's body as an array. */
        public static function json(JsonResponse $response): array
        {
            return json_decode($response->getContent(), true);
        }

        /**
         * Messages logged so far, optionally of one level.
         *
         * @return string[]
         */
        public static function logged(?string $level = null): array
        {
            return collect(LoggerManager::$records)->filter(fn (array $record) => $level === null || $record['level'] === $level)->map(fn (array $record) => (string) $record['message'])->values()->all();
        }

        /** Ledger's own migrations, on top of the host tables they add to. */
        protected static function schema(): void
        {
            $schema = static::$capsule->getConnection('testing')->getSchemaBuilder();

            // the host's transactions table, with what Ledger's own migration adds to it
            $texts   = ['public_id', 'company_uuid', 'owner_uuid', 'owner_type', 'customer_uuid', 'customer_type', 'gateway_uuid', 'gateway_transaction_id', 'gateway', 'currency', 'description', 'reference', 'type', 'direction', 'status', 'settlement_status', 'settled_currency', 'payment_method', 'parent_transaction_uuid', 'notes', 'subject_uuid', 'subject_type', 'payer_uuid', 'payer_type', 'payee_uuid', 'payee_type', 'context_uuid', 'context_type', 'meta', '_key', 'settled_at', 'period', 'tags', 'ip_address', 'failure_reason', 'failure_code', 'initiator_uuid', 'initiator_type', 'voided_at', 'reversed_at', 'expires_at'];
            $numbers = ['amount', 'net_amount', 'fee_amount', 'tax_amount', 'balance_after', 'settled_amount', 'exchange_rate'];
            $schema->create('transactions', function (Blueprint $table) use ($texts, $numbers) {
                $table->increments('id');
                $table->string('uuid')->nullable();
                array_map(fn ($column) => $table->text($column)->nullable(), $texts);
                array_map(fn ($column) => $table->bigInteger($column)->nullable(), $numbers);
                $table->timestamps();
                $table->softDeletes();
            });
            $schema->create('settings', function (Blueprint $table) {
                $table->increments('id');
                $table->string('key')->unique();
                $table->text('value')->nullable();
            });
            $schema->create('users', function (Blueprint $table) {
                $table->string('uuid')->primary();
                $table->string('public_id')->nullable();
                $table->string('company_uuid')->nullable();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('type')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
            $schema->create('permissions', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('name')->unique();
                $table->string('guard_name')->nullable();
                $table->timestamps();
            });
            foreach (['orders', 'templates', 'contacts', 'customers'] as $name) {
                $schema->create($name, function (Blueprint $table) {
                    $table->string('uuid')->primary();
                    $table->string('name')->nullable();
                    $table->string('email')->nullable();
                    $table->softDeletes();
                    $table->timestamps();
                });
            }

            // data repairs and changes to the host's own tables are not what a fresh test database needs
            $skip = ['000016_extend_transactions', '000022_heal', '000023_backfill', 'settlement_status_to_transactions', 'widen_ledger_currency', 'widen_transaction_settled'];
            foreach (glob(dirname(__DIR__, 2) . '/migrations/*.php') as $file) {
                if (!Str::contains($file, $skip)) {
                    (require $file)->up();
                }
            }
        }
    }
}

namespace {
    if (!function_exists('auth')) {
        function auth(): object
        {
            return new Fleetbase\Ledger\Tests\CreditNotes\WorldAuthGuard();
        }
    }

    if (!function_exists('abort_unless')) {
        function abort_unless(mixed $boolean, int $code, string $message = '', array $headers = []): void
        {
            if (!$boolean) {
                abort($code, $message, $headers);
            }
        }
    }
}
