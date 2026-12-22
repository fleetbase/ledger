<?php

/*
 * Test doubles and helpers shared by InvoiceControllerTest and PublicInvoiceControllerTest.
 * Not a test file itself: each test file requires it, so either one runs on its own.
 */

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Ledger\DTO\GatewayResponse;
use Fleetbase\Ledger\DTO\RefundRequest;
use Fleetbase\Ledger\Models\Gateway;
use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Services\PaymentService;
use Fleetbase\Ledger\Services\TalerRefundVerificationService;
use Fleetbase\Models\Template;
use Fleetbase\Services\TemplateRenderService;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

// The views are Laravel's: a test only has to know which one was asked for, and for which invoice.
if (!function_exists('Fleetbase\Ledger\Support\view')) {
    eval('namespace Fleetbase\Ledger\Support; function view($name, $data = []) { return new class($name . " " . ($data["number"] ?? "")) { public function __construct(private string $html) {} public function render() { return $this->html; } }; }');
}

/** Reversible stand-in for Laravel's encrypter, so encrypted casts work without an app key. */
class InvoiceControllerEncrypter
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

class InvoiceControllerRequest extends Request
{
    public function validate(array $rules, ...$params)
    {
        return $this->all();
    }
}

class InvoiceControllerServiceSpy extends InvoiceService
{
    public array $calls              = [];
    public ?Throwable $sendException = null;

    public function __construct()
    {
    }

    public function recogniseRevenue(Invoice $invoice): void
    {
        $this->calls[] = ['recogniseRevenue', $invoice->uuid, (int) $invoice->total_amount];
    }

    public function autoSendOnCreation(Invoice $invoice): Invoice
    {
        $this->calls[] = ['autoSendOnCreation', $invoice->uuid];

        return $invoice;
    }

    public function recordPayment(Invoice $invoice, int $amount, array $options = []): Invoice
    {
        $this->calls[] = ['recordPayment', $invoice->uuid, $amount, $options];
        $invoice->amount_paid += $amount;
        $invoice->balance -= $amount;
        $invoice->status = $invoice->balance <= 0 ? 'paid' : 'partial';
        $invoice->save();

        return $invoice;
    }

    public function send(Invoice $invoice, array $email = []): Invoice
    {
        $this->calls[] = ['send', $invoice->uuid, $email];

        if ($this->sendException) {
            throw $this->sendException;
        }

        $invoice->markAsSent();

        return $invoice;
    }

    public function createFromOrder(Order $order, array $options = [], ?object $purchaseRate = null): Invoice
    {
        $this->calls[] = ['createFromOrder', $order->uuid];

        return invoiceControllerInvoice([
            'order_uuid' => $order->uuid,
            'status'     => 'draft',
        ]);
    }
}

class InvoiceControllerPaymentService extends PaymentService
{
    public array $calls = [];
    public GatewayResponse $response;

    public function __construct()
    {
    }

    public function refund(string $gatewayIdentifier, RefundRequest $request): GatewayResponse
    {
        $this->calls[] = [$gatewayIdentifier, $request];

        return $this->response;
    }
}

class InvoiceControllerVerifier extends TalerRefundVerificationService
{
    public array $result = [];
    public array $calls  = [];

    public function __construct()
    {
    }

    public function verifyRefund(GatewayTransaction $refund, ?Gateway $gateway = null): array
    {
        $this->calls[] = $refund->uuid;

        return $this->result;
    }
}

class InvoiceControllerTemplateRenderer extends TemplateRenderService
{
    public array $calls = [];

    public function renderToHtml(Template $template, ?Model $subject = null): string
    {
        $this->calls[] = ['html', $template->context_type, $subject?->uuid];

        return '<article>Rendered invoice</article>';
    }

    public function renderToPdf(Template $template, ?Model $subject = null)
    {
        $this->calls[] = ['pdf', $template->context_type, $subject?->uuid];

        return new class {
            public function download(string $filename): Illuminate\Http\Response
            {
                return new Illuminate\Http\Response('PDF', 200, [
                    'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                ]);
            }
        };
    }
}

function invoiceControllerRequest(array $input = []): InvoiceControllerRequest
{
    return InvoiceControllerRequest::create('/ledger/invoices', 'POST', $input);
}

function bootInvoiceControllerDatabase(): void
{
    // Encrypted casts (gateway config) need an encrypter; tests have no app key.
    Model::encryptUsing(new InvoiceControllerEncrypter());
    $capsule    = new Capsule(Container::getInstance());
    $dispatcher = new Dispatcher(Container::getInstance());
    $database   = tempnam(sys_get_temp_dir(), 'ledger-invoice-controller-');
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
    session(['company' => 'company-invoice-controller']);

    $schema = $capsule->getConnection('testing')->getSchemaBuilder();
    $schema->create('ledger_invoices', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid');
        $table->string('customer_uuid')->nullable();
        $table->string('customer_type')->nullable();
        $table->string('order_uuid')->nullable();
        $table->string('transaction_uuid')->nullable();
        $table->string('template_uuid')->nullable();
        $table->string('number')->nullable();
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
        $table->timestamp('viewed_at')->nullable();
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
    $schema->create('orders', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('_key')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('customer_uuid')->nullable();
        $table->string('customer_type')->nullable();
        $table->text('meta')->nullable();
        $table->string('tracking_number')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    foreach (['customers'] as $tableName) {
        $schema->create($tableName, function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('tracking_number')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
    $schema->create('templates', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('context_type')->nullable();
        $table->text('content')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('ledger_gateways', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid');
        $table->string('name')->nullable();
        $table->string('driver');
        $table->text('config')->nullable();
        $table->boolean('is_sandbox')->default(false);
        $table->string('environment')->nullable();
        $table->string('status');
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('ledger_gateway_transactions', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid');
        $table->string('gateway_uuid')->nullable();
        $table->string('gateway_reference_id')->nullable();
        $table->string('type');
        $table->string('event_type')->nullable();
        $table->bigInteger('amount')->nullable();
        $table->string('currency')->nullable();
        $table->string('status');
        $table->text('message')->nullable();
        $table->text('raw_response')->nullable();
        $table->timestamp('processed_at')->nullable();
        $table->string('refund_status')->nullable();
        $table->timestamp('refund_accepted_at')->nullable();
        $table->timestamp('refund_expires_at')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('transactions', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid');
        $table->string('context_uuid')->nullable();
        $table->string('subject_uuid')->nullable();
        $table->string('type');
        $table->string('reference')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
}

function invoiceControllerInvoice(array $attributes = []): Invoice
{
    static $sequence = 0;
    $sequence++;

    return Invoice::withoutEvents(function () use ($attributes, $sequence) {
        $invoice = new Invoice();
        $invoice->forceFill(array_merge([
            'uuid'         => 'invoice-controller-' . $sequence,
            'public_id'    => 'invoice_public_' . $sequence,
            'company_uuid' => 'company-invoice-controller',
            'number'       => 'INV-' . $sequence,
            'date'         => '2026-01-01',
            'subtotal'     => 0,
            'tax'          => 0,
            'total_amount' => 0,
            'amount_paid'  => 0,
            'balance'      => 0,
            'currency'     => 'USD',
            'status'       => 'draft',
            'meta'         => [],
        ], $attributes));
        $invoice->save();

        return $invoice;
    });
}

function invoiceControllerGateway(string $driver = 'taler'): Gateway
{
    return Gateway::withoutEvents(function () use ($driver) {
        $gateway = new Gateway();
        $gateway->forceFill([
            'uuid'         => 'gateway-invoice-controller-' . $driver,
            'public_id'    => 'gateway_public_' . $driver,
            'company_uuid' => 'company-invoice-controller',
            'name'         => ucfirst($driver),
            'driver'       => $driver,
            'is_sandbox'   => true,
            'environment'  => 'sandbox',
            'status'       => 'active',
        ]);
        $gateway->save();

        return $gateway;
    });
}

function invoiceControllerGatewayTransaction(Gateway $gateway, array $attributes = []): GatewayTransaction
{
    static $sequence = 0;
    $sequence++;

    return GatewayTransaction::withoutEvents(function () use ($gateway, $attributes, $sequence) {
        $transaction = new GatewayTransaction();
        $transaction->forceFill(array_merge([
            'uuid'                 => 'invoice-gateway-transaction-' . $sequence,
            'public_id'            => 'gtxn_invoice_' . $sequence,
            'company_uuid'         => $gateway->company_uuid,
            'gateway_uuid'         => $gateway->uuid,
            'gateway_reference_id' => 'provider-payment-' . $sequence,
            'type'                 => 'purchase',
            'event_type'           => GatewayResponse::EVENT_PAYMENT_SUCCEEDED,
            'amount'               => 1000,
            'currency'             => 'USD',
            'status'               => 'succeeded',
            'raw_response'         => [],
        ], $attributes));
        $transaction->save();

        return $transaction;
    });
}

function invoiceControllerTemplate(string $contextType = 'ledger-invoice'): Template
{
    return Template::withoutEvents(function () use ($contextType) {
        $template = new Template();
        $template->forceFill([
            'uuid'         => 'template-invoice-controller-' . str_replace('-', '_', $contextType),
            'public_id'    => 'template_public_' . str_replace('-', '_', $contextType),
            'company_uuid' => 'company-invoice-controller',
            'name'         => 'Invoice Template',
            'context_type' => $contextType,
            'content'      => [],
        ]);
        $template->save();

        return $template;
    });
}

/** Stands in for the PDF writer: keeps what it was given to write. */
function invoiceControllerPdfWriter(): object
{
    $writer = new class {
        public string $html = '';
        public mixed $paper = null;

        public function loadHTML(string $html, ?string $encoding = null): static
        {
            $this->html = $html;

            return $this;
        }

        public function setPaper($paper): static
        {
            $this->paper = $paper;

            return $this;
        }

        public function download(string $filename): Illuminate\Http\Response
        {
            return new Illuminate\Http\Response('PDF', 200, ['Content-Disposition' => 'attachment; filename="' . $filename . '"']);
        }
    };
    Container::getInstance()->instance('dompdf.wrapper', $writer);
    Facade::clearResolvedInstance('dompdf.wrapper');

    return $writer;
}

/** The table of what was done with an invoice, as its migration makes it. */
function invoiceControllerActivityTable(): void
{
    Capsule::schema()->create('ledger_invoice_activities', function (Blueprint $table) {
        $table->increments('id');
        $table->string('uuid');
        $table->string('company_uuid')->nullable();
        $table->string('invoice_uuid');
        $table->string('user_uuid')->nullable();
        $table->string('event');
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    invoiceControllerCompanyTables();
}

/** The company and its settings, which live on core's connection. */
function invoiceControllerCompanyTables(): void
{
    $schema = Capsule::schema('mysql');
    if (!$schema->hasTable('companies')) {
        $schema->create('companies', function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
    if (!$schema->hasTable('settings')) {
        $schema->create('settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key');
            $table->text('value')->nullable();
        });
    }
}
