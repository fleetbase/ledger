<?php

namespace Fleetbase\Ledger\Tests\Accounting {
    use Fleetbase\Ledger\Accounting\AccountingCredentials;
    use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
    use Fleetbase\Ledger\Accounting\DTO\TokenSet;
    use Fleetbase\Ledger\Accounting\Services\ConnectionManager;
    use Fleetbase\Ledger\Accounting\Services\MappingService;
    use Fleetbase\Ledger\Accounting\Services\OAuthStateService;
    use Fleetbase\Ledger\Accounting\Services\PaymentPuller;
    use Fleetbase\Ledger\Accounting\Services\ReferenceService;
    use Fleetbase\Ledger\Accounting\Services\SyncProcessor;
    use Fleetbase\Ledger\Accounting\Services\SyncQueue;
    use Fleetbase\Ledger\Models\Account;
    use Fleetbase\Ledger\Models\AccountingConnection;
    use Fleetbase\Ledger\Models\AccountingLink;
    use Fleetbase\Ledger\Models\AccountingMapping;
    use Fleetbase\Ledger\Models\AccountingReference;
    use Fleetbase\Ledger\Models\AccountingSyncJob;
    use Fleetbase\Ledger\Models\Invoice;
    use Fleetbase\Ledger\Models\InvoiceItem;
    use Fleetbase\Ledger\Models\Journal;
    use Fleetbase\Ledger\Models\Transaction;
    use Fleetbase\Ledger\Services\InvoiceService;
    use Fleetbase\Ledger\Services\LedgerService;
    use Fleetbase\Models\User;
    use Fleetbase\Support\NotificationRegistry;
    use Fleetbase\TestSupport\EventRecorder;
    use Fleetbase\TestSupport\LoggerManager;
    use Illuminate\Container\Container;
    use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
    use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Support\Str;

    /** Records the jobs handed to the bus instead of running them. */
    class BusSpy implements BusDispatcher
    {
        public array $jobs = [];

        public function dispatch($command)
        {
            $this->jobs[] = $command;

            return $command;
        }

        public function dispatchSync($command, $handler = null)
        {
            return $this->dispatch($command);
        }

        public function dispatchNow($command, $handler = null)
        {
            return $this->dispatch($command);
        }

        public function hasCommandHandler($command)
        {
            return false;
        }

        public function getCommandHandler($command)
        {
            return false;
        }

        public function pipeThrough(array $pipes)
        {
            return $this;
        }

        public function map(array $map)
        {
            return $this;
        }

        /** The jobs of one class. */
        public function of(string $class): array
        {
            return array_values(array_filter($this->jobs, fn ($job) => $job instanceof $class));
        }
    }

    /** Records what the notification dispatcher was told. */
    class NotificationSpy implements NotificationDispatcher
    {
        public array $sent = [];

        public bool $throw = false;

        public function send($notifiables, $notification)
        {
            if ($this->throw) {
                throw new \RuntimeException('mail is down');
            }
            $this->sent[] = [$notifiables, $notification];
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            $this->send($notifiables, $notification);
        }
    }

    /** Reversible stand-in for Laravel's encrypter, so encrypted casts work without an app key. */
    class TestEncrypter
    {
        public function encrypt(mixed $value, bool $serialize = true): string
        {
            return 'enc:' . base64_encode(serialize($value));
        }

        public function decrypt(string $payload, bool $unserialize = true): mixed
        {
            return unserialize(base64_decode(substr($payload, 4)));
        }

        public function getKey(): string
        {
            return 'test';
        }

        public function getAllKeys(): array
        {
            return ['test'];
        }

        public function getPreviousKeys(): array
        {
            return [];
        }
    }

    /** Journal entries are not what these tests are about. */
    class LedgerSpy extends LedgerService
    {
        public array $entries = [];

        public function createJournalEntry(Account $debitAccount, Account $creditAccount, int $amount, string $description = '', array $options = []): Journal
        {
            $this->entries[] = compact('amount', 'description', 'options');

            return new Journal(['amount' => $amount, 'description' => $description]);
        }
    }

    /** A console user whose type and permissions a test chooses. */
    class TestUser extends User
    {
        public array $allowed = [];

        public function hasPermissionTo($permission, $guardName = null): bool
        {
            return in_array(is_object($permission) ? $permission->name : $permission, $this->allowed, true);
        }
    }

    /**
     * What `auth()` returns in the test harness. While a test of this suite is acting as someone
     * it answers with that user; otherwise it defers to the guard other test files use.
     */
    class TestAuthGuard
    {
        public static bool $active = false;

        public static ?User $user = null;

        public function user(): ?User
        {
            if (static::$active) {
                return static::$user;
            }

            return class_exists(\SearchControllerAuthGuard::class, false) ? (new \SearchControllerAuthGuard())->user() : null;
        }
    }

    /**
     * Everything an accounting sync test stands on: a sqlite database with the real accounting
     * migrations, the fake provider, the services wired the way the container wires them, and
     * spies where a test would otherwise reach a queue, a mailer or a clock.
     */
    class AccountingSyncWorld
    {
        public const COMPANY = 'company-accounting-sync';

        public static FakeAccountingProvider $provider;

        public static AccountingProviderRegistry $registry;

        public static BusSpy $bus;

        public static NotificationSpy $notifications;

        public static LedgerSpy $ledger;

        public static Capsule $capsule;

        public static int $counter = 0;

        public static function boot(?FakeAccountingProvider $provider = null): void
        {
            $container  = Container::getInstance();
            $capsule    = new Capsule($container);
            $dispatcher = new Dispatcher($container);
            $database   = tempnam(sys_get_temp_dir(), 'ledger-accounting-sync-');
            $capsule->setEventDispatcher($dispatcher);
            Model::setEventDispatcher($dispatcher);
            Model::clearBootedModels();
            Model::encryptUsing(new TestEncrypter());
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
            static::schema();

            Carbon::setTestNow();
            EventRecorder::reset();
            LoggerManager::$records = [];
            Cache::flush();
            Cache::getStore()->locks = [];
            session(['company' => static::COMPANY, 'user' => null]);
            // Core's permission model asks which guard is the default.
            config()->set('auth.defaults.guard', 'sanctum');
            TestAuthGuard::$active = false;
            TestAuthGuard::$user   = null;

            static::$provider      = $provider ?? new FakeAccountingProvider();
            static::$registry      = (new AccountingProviderRegistry($container))->register(static::$provider->key(), static::$provider);
            static::$bus           = new BusSpy();
            static::$notifications = new NotificationSpy();
            static::$ledger        = new LedgerSpy();

            // Core's model traits ask the container for the current request.
            $container->instance('request', Request::create('/'));
            $container->instance(AccountingProviderRegistry::class, static::$registry);
            $container->instance(BusDispatcher::class, static::$bus);
            $container->instance(NotificationDispatcher::class, static::$notifications);
            Facade::clearResolvedInstance(BusDispatcher::class);
            Facade::clearResolvedInstance(NotificationDispatcher::class);

            $queue       = new SyncQueue();
            $states      = new OAuthStateService();
            $connections = new ConnectionManager(static::$registry, $states, $queue);
            $invoices    = new InvoiceService(static::$ledger);
            $puller      = new PaymentPuller(static::$registry, $connections, $invoices);
            $container->instance(SyncQueue::class, $queue);
            $container->instance(OAuthStateService::class, $states);
            $container->instance(ConnectionManager::class, $connections);
            $container->instance(InvoiceService::class, $invoices);
            $container->instance(PaymentPuller::class, $puller);
            $container->instance(ReferenceService::class, new ReferenceService(static::$registry, $connections));
            $container->instance(MappingService::class, new MappingService(static::$registry, $queue));
            $container->instance(SyncProcessor::class, new SyncProcessor(static::$registry, $connections, $queue, $puller));
        }

        /**
         * Put back what `boot()` changed for the whole process, so the test files that run
         * after these find the harness as they expect it.
         */
        public static function tearDown(): void
        {
            Carbon::setTestNow();
            TestAuthGuard::$active = false;
            TestAuthGuard::$user   = null;
            Model::encryptUsing(null);
            config()->set('auth.defaults.guard', null);
            // The harness's session lasts the whole run: nobody stays signed in after a test.
            session(['user' => null]);

            $container = Container::getInstance();
            foreach ([
                'request', AccountingProviderRegistry::class, BusDispatcher::class, NotificationDispatcher::class, SyncQueue::class, OAuthStateService::class,
                ConnectionManager::class, InvoiceService::class, PaymentPuller::class, ReferenceService::class, MappingService::class, SyncProcessor::class,
            ] as $abstract) {
                $container->forgetInstance($abstract);
            }
            Facade::clearResolvedInstance(BusDispatcher::class);
            Facade::clearResolvedInstance(NotificationDispatcher::class);
        }

        public static function queue(): SyncQueue
        {
            return Container::getInstance()->make(SyncQueue::class);
        }

        public static function connections(): ConnectionManager
        {
            return Container::getInstance()->make(ConnectionManager::class);
        }

        public static function processor(): SyncProcessor
        {
            return Container::getInstance()->make(SyncProcessor::class);
        }

        public static function puller(): PaymentPuller
        {
            return Container::getInstance()->make(PaymentPuller::class);
        }

        public static function reference(): ReferenceService
        {
            return Container::getInstance()->make(ReferenceService::class);
        }

        public static function mappings(): MappingService
        {
            return Container::getInstance()->make(MappingService::class);
        }

        public static function states(): OAuthStateService
        {
            return Container::getInstance()->make(OAuthStateService::class);
        }

        /**
         * A connected connection with live tokens, unless told otherwise.
         */
        public static function connection(array $attributes = [], ?TokenSet $tokens = null, bool $withTokens = true): AccountingConnection
        {
            $company    = $attributes['company_uuid'] ?? static::COMPANY;
            $provider   = $attributes['provider'] ?? static::$provider->key();
            $credential = $withTokens
                ? AccountingCredentials::storeTokens($company, $provider, $tokens ?? new TokenSet('access-0', 'refresh-0', now()->addHour()))
                : null;

            return AccountingConnection::create(array_merge([
                'company_uuid'    => $company,
                'provider'        => $provider,
                'status'          => AccountingConnection::STATUS_CONNECTED,
                'credential_uuid' => $credential?->uuid,
                'external_id'     => 'org-1',
                'external_name'   => 'Acme Books',
                'currency'        => 'USD',
                'connected_at'    => now()->subDay(),
            ], $attributes));
        }

        public static function customer(array $attributes = []): Model
        {
            $uuid = $attributes['uuid'] ?? (string) Str::uuid();
            static::$capsule->table('customers')->insert(array_merge(['uuid' => $uuid, 'name' => 'Northwind', 'email' => 'ap@northwind.test', 'created_at' => now(), 'updated_at' => now()], $attributes));

            return \Fleetbase\Models\Customer::query()->where('uuid', $uuid)->first();
        }

        /**
         * A sent invoice for 1,000 with one line, for a customer that exists.
         *
         * @param array<int, array<string, mixed>>|null $items its lines (default: one of 1,000 with no tax)
         */
        public static function invoice(array $attributes = [], ?array $items = null): Invoice
        {
            $n = ++static::$counter;
            if (!array_key_exists('customer_uuid', $attributes)) {
                $attributes['customer_uuid'] = static::customer()->uuid;
            }

            $invoice = Invoice::withoutEvents(function () use ($attributes, $n) {
                $invoice = new Invoice();
                $invoice->forceFill(array_merge([
                    'uuid'          => (string) Str::uuid(),
                    'public_id'     => 'invoice_' . $n,
                    'company_uuid'  => static::COMPANY,
                    'customer_type' => 'customer',
                    'number'        => 'INV-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                    'date'          => now()->toDateString(),
                    'currency'      => 'USD',
                    'status'        => 'sent',
                    'subtotal'      => 1000,
                    'tax'           => 0,
                    'total_amount'  => 1000,
                    'amount_paid'   => 0,
                    'balance'       => 1000,
                ], $attributes));
                $invoice->save();

                return $invoice;
            });

            foreach ($items ?? [['description' => 'Delivery', 'quantity' => 1, 'unit_price' => 1000, 'amount' => 1000, 'tax_rate' => 0, 'tax_amount' => 0]] as $item) {
                InvoiceItem::withoutEvents(fn () => (new InvoiceItem())->forceFill(array_merge(['uuid' => (string) Str::uuid(), 'invoice_uuid' => $invoice->uuid], $item))->save());
            }

            return $invoice;
        }

        /**
         * A payment recorded on an invoice the way `InvoiceService::recordPayment()` leaves it.
         */
        public static function payment(Invoice $invoice, array $attributes = []): Transaction
        {
            return Transaction::withoutEvents(function () use ($invoice, $attributes) {
                $payment = new Transaction();
                $payment->forceFill(array_merge([
                    'uuid'           => (string) Str::uuid(),
                    'public_id'      => 'transaction_' . ++static::$counter,
                    'company_uuid'   => $invoice->company_uuid,
                    'subject_uuid'   => $invoice->uuid,
                    'subject_type'   => Invoice::class,
                    'amount'         => 400,
                    'net_amount'     => 400,
                    'currency'       => $invoice->currency,
                    'type'           => 'invoice_payment',
                    'direction'      => 'credit',
                    'status'         => Transaction::STATUS_SUCCESS,
                    'payment_method' => 'cash',
                    'reference'      => 'RCPT-1',
                    'settled_at'     => now(),
                    'meta'           => ['origin' => 'manual'],
                ], $attributes));
                $payment->save();

                return $payment;
            });
        }

        public static function link(AccountingConnection $connection, string $type, string $localUuid, array $attributes = []): AccountingLink
        {
            return AccountingLink::create(array_merge([
                'company_uuid'    => $connection->company_uuid,
                'connection_uuid' => $connection->uuid,
                'local_type'      => $type,
                'local_uuid'      => $localUuid,
                'external_type'   => ucfirst($type),
                'external_id'     => $type . '-ext-' . ++static::$counter,
                'origin'          => AccountingLink::ORIGIN_LOCAL,
                'state'           => AccountingLink::STATE_SYNCED,
            ], $attributes));
        }

        public static function job(AccountingConnection $connection, array $attributes = []): AccountingSyncJob
        {
            $job = AccountingSyncJob::create(array_merge([
                'company_uuid'    => $connection->company_uuid,
                'connection_uuid' => $connection->uuid,
                'action'          => AccountingSyncJob::ACTION_PUSH_INVOICE,
                'local_type'      => AccountingLink::TYPE_INVOICE,
                'local_uuid'      => (string) Str::uuid(),
                'state'           => AccountingSyncJob::STATE_QUEUED,
                'attempts'        => 0,
                'next_attempt_at' => now(),
                'triggered_by'    => AccountingSyncJob::TRIGGER_EVENT,
            ], $attributes));

            // Timestamps a test wants in the past are not fillable.
            if ($dates = array_intersect_key($attributes, array_flip(['created_at', 'updated_at']))) {
                AccountingSyncJob::query()->where('uuid', $job->uuid)->toBase()->update($dates);
            }

            return $job->refresh();
        }

        public static function mapping(AccountingConnection $connection, string $kind, string $localKey, string $externalId, array $attributes = []): AccountingMapping
        {
            return AccountingMapping::create(array_merge([
                'company_uuid'    => $connection->company_uuid,
                'connection_uuid' => $connection->uuid,
                'kind'            => $kind,
                'local_key'       => $localKey,
                'external_id'     => $externalId,
            ], $attributes));
        }

        public static function referenceRow(AccountingConnection $connection, string $kind, string $externalId, array $attributes = []): AccountingReference
        {
            return AccountingReference::create(array_merge([
                'company_uuid'    => $connection->company_uuid,
                'connection_uuid' => $connection->uuid,
                'kind'            => $kind,
                'external_id'     => $externalId,
                'name'            => 'Row ' . $externalId,
                'active'          => true,
                'fetched_at'      => now(),
            ], $attributes));
        }

        /**
         * Act as a console user: an administrator of the instance, or a company user with the
         * permissions given (`['ledger view accounting-sync']`). Null signs out.
         */
        public static function actAs(?string $type = 'admin', array $permissions = []): ?TestUser
        {
            TestAuthGuard::$active = true;
            TestAuthGuard::$user   = null;
            if ($type === null) {
                session(['user' => null]);

                return null;
            }

            $user = new TestUser();
            $user->forceFill(['uuid' => (string) Str::uuid(), 'company_uuid' => static::COMPANY, 'name' => 'Pat Example', 'type' => $type]);
            $user->allowed = $permissions;
            static::$capsule->table('users')->insert(['uuid' => $user->uuid, 'company_uuid' => static::COMPANY, 'name' => 'Pat Example', 'type' => $type, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($permissions as $permission) {
                static::$capsule->table('permissions')->insertOrIgnore(['id' => (string) Str::uuid(), 'name' => $permission, 'guard_name' => 'sanctum']);
            }
            // Raw inserts fire no model events: retire core's worker copy of the permissions
            // table as a Permission write would (core-api's PermissionIndex, where installed).
            if ($permissions && class_exists(\Fleetbase\Support\PermissionIndex::class)) {
                \Fleetbase\Support\PermissionIndex::flush();
            }
            session(['user' => $user->uuid]);

            return TestAuthGuard::$user = $user;
        }

        /**
         * Let a user hear about accounting sync trouble, the way the console's notification
         * settings would.
         */
        public static function subscribe(string $notification, string $company = self::COMPANY): string
        {
            $uuid = (string) Str::uuid();
            $key  = Str::camel(str_replace('\\', '', $notification)) . '__' . Str::camel($notification::$name);
            static::$capsule->table('users')->insert(['uuid' => $uuid, 'company_uuid' => $company, 'name' => 'Bookkeeper', 'created_at' => now(), 'updated_at' => now()]);
            NotificationRegistry::register([$notification]);
            static::setting('company.' . $company . '.notification_settings', [
                $key => ['notifiables' => [['definition' => User::class, 'primaryKey' => 'uuid', 'key' => $uuid]]],
            ]);

            return $uuid;
        }

        /**
         * Store a core setting. Written straight to the table: core's own `configure()` reaches
         * for a cache helper this harness leaves to other test files.
         */
        public static function setting(string $key, mixed $value): void
        {
            static::$capsule->table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
        }

        public static function request(array $input = [], string $method = 'POST'): Request
        {
            return Request::create('/', $method, $input);
        }

        /**
         * A JSON response's body as an array.
         */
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
            return collect(LoggerManager::$records)
                ->filter(fn (array $record) => $level === null || $record['level'] === $level)
                ->map(fn (array $record) => (string) $record['message'])
                ->values()
                ->all();
        }

        protected static function schema(): void
        {
            $schema = static::$capsule->getConnection('testing')->getSchemaBuilder();

            // The accounting tables come from the real migrations, so they are tested too.
            foreach (glob(dirname(__DIR__, 2) . '/migrations/2026_12_11_00000*_create_ledger_accounting_*.php') as $migration) {
                (require $migration)->up();
            }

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
            $schema->create('customers', function (Blueprint $table) {
                $table->string('uuid')->primary();
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
            foreach (['orders', 'templates'] as $name) {
                $schema->create($name, function (Blueprint $table) {
                    $table->string('uuid')->primary();
                    $table->softDeletes();
                    $table->timestamps();
                });
            }
            $schema->create('ledger_invoices', function (Blueprint $table) {
                $table->string('uuid')->primary();
                $table->string('public_id')->nullable()->unique();
                $table->string('_key')->nullable();
                foreach (['company_uuid', 'customer_uuid', 'customer_type', 'order_uuid', 'transaction_uuid', 'template_uuid', 'currency'] as $column) {
                    $table->string($column)->nullable();
                }
                $table->string('number')->nullable()->unique();
                $table->date('date')->nullable();
                $table->date('due_date')->nullable();
                foreach (['subtotal', 'tax', 'total_amount', 'amount_paid', 'balance'] as $column) {
                    $table->bigInteger($column)->default(0);
                }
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
                $table->text('description')->nullable();
                $table->integer('quantity')->default(1);
                $table->bigInteger('unit_price')->default(0);
                $table->bigInteger('amount')->default(0);
                $table->decimal('tax_rate', 8, 2)->default(0);
                $table->bigInteger('tax_amount')->default(0);
                $table->text('meta')->nullable();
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
        }
    }
}

namespace {
    if (!function_exists('auth')) {
        function auth(): object
        {
            return new Fleetbase\Ledger\Tests\Accounting\TestAuthGuard();
        }
    }
}
