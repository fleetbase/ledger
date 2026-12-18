<?php

use Fleetbase\Ledger\DTO\GatewayResponse;
use Fleetbase\Ledger\DTO\PurchaseRequest;
use Fleetbase\Ledger\DTO\RefundRequest;
use Fleetbase\Ledger\Events\RefundProcessed;
use Fleetbase\Ledger\Gateways\AbstractGatewayDriver;
use Fleetbase\Ledger\Listeners\HandleProcessedRefund;
use Fleetbase\Ledger\Models\Account;
use Fleetbase\Ledger\Models\Gateway;
use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Models\Journal;
use Fleetbase\Ledger\Observers\InvoiceObserver;
use Fleetbase\Ledger\PaymentGatewayManager;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Support\Pallet\Extension;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * What the credit note and Pallet tests stand on: Pallet's test case (a Laravel app on SQLite) with
 * Ledger's own migrations run beside it, the listeners Ledger's provider would bind, and a gateway
 * that keeps what it was asked to refund. These tests run where Pallet is installed beside Ledger.
 */

/** A gateway that refunds what it is asked to, or refuses. */
class LedgerPalletFakeDriver extends AbstractGatewayDriver
{
    public static array $refunds = [];

    public static bool $refuses = false;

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
        throw new RuntimeException('Not used.');
    }

    public function refund(RefundRequest $request): GatewayResponse
    {
        if (static::$refuses) {
            return GatewayResponse::failure(eventType: GatewayResponse::EVENT_REFUND_FAILED, message: 'The card was closed.');
        }
        static::$refunds[] = ['payment' => $request->gatewayTransactionId, 'amount' => $request->amount, 'credit_note' => $request->metadata['credit_note_uuid'] ?? null];

        return GatewayResponse::success(gatewayTransactionId: $request->gatewayTransactionId, eventType: GatewayResponse::EVENT_REFUND_PROCESSED, amount: $request->amount, currency: $request->currency);
    }
}

function ledgerPalletWorld(): void
{
    config(['queue.default' => 'sync', 'cache.default' => 'array', 'logging.channels.ledger' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class]]);
    config('app.key') || config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);

    // the host's transactions table, with what Ledger's own migration adds to it
    $texts   = ['public_id', 'company_uuid', 'owner_uuid', 'owner_type', 'customer_uuid', 'customer_type', 'gateway_uuid', 'gateway_transaction_id', 'gateway', 'currency', 'description', 'reference', 'type', 'direction', 'status', 'settlement_status', 'settled_currency', 'payment_method', 'parent_transaction_uuid', 'notes', 'subject_uuid', 'subject_type', 'payer_uuid', 'payer_type', 'payee_uuid', 'payee_type', 'context_uuid', 'context_type', 'meta', '_key', 'settled_at', 'period', 'tags', 'ip_address', 'failure_reason', 'failure_code', 'initiator_uuid', 'initiator_type', 'voided_at', 'reversed_at', 'expires_at'];
    $numbers = ['amount', 'net_amount', 'fee_amount', 'tax_amount', 'balance_after', 'settled_amount', 'exchange_rate'];
    if (!Schema::hasTable('transactions')) {
        Schema::create('transactions', function ($table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
    $has = Schema::getColumnListing('transactions');
    if (array_diff([...$texts, ...$numbers], $has)) {
        Schema::table('transactions', function ($table) use ($texts, $numbers, $has) {
            array_map(fn ($column) => $table->text($column)->nullable(), array_diff($texts, $has));
            array_map(fn ($column) => $table->bigInteger($column)->nullable(), array_diff($numbers, $has));
        });
    }
    if (!Schema::hasTable('ledger_invoices')) {
        // data repairs and changes to the host's own tables are not what a fresh test database needs
        $skip = ['000016_extend_transactions', '000022_heal', '000023_backfill', 'settlement_status_to_transactions', 'widen_ledger_currency', 'widen_transaction_settled'];
        $from = dirname((new ReflectionClass(Invoice::class))->getFileName(), 3) . '/migrations';
        foreach (glob("{$from}/*.php") as $file) {
            if (!Str::contains($file, $skip)) {
                (require $file)->up();
            }
        }
    }
    Extension::flush();

    // what LedgerServiceProvider binds, which the SQLite lane cannot boot whole
    app()->singleton(PaymentGatewayManager::class, fn ($app) => new PaymentGatewayManager($app));
    app(PaymentGatewayManager::class)->extend('fake', fn () => new LedgerPalletFakeDriver());
    Invoice::flushEventListeners();
    Invoice::clearBootedModels();
    Invoice::observe(InvoiceObserver::class);
    Event::forget(RefundProcessed::class);
    Event::listen(RefundProcessed::class, HandleProcessedRefund::class);
    LedgerPalletFakeDriver::$refunds = [];
    LedgerPalletFakeDriver::$refuses = false;
}

/** An invoice made in Ledger itself, with its revenue recognised: `[description, quantity, unit price, tax rate]` a line. */
function ledgerInvoice(string $company, array $lines, array $more = []): Invoice
{
    $invoice = Invoice::create($more + ['company_uuid' => $company, 'customer_uuid' => (string) Str::uuid(), 'customer_type' => 'fleet-ops:contact', 'currency' => 'SGD', 'status' => 'draft', 'date' => now()]);
    foreach ($lines as [$description, $quantity, $price, $rate]) {
        InvoiceItem::create(['invoice_uuid' => $invoice->uuid, 'description' => $description, 'quantity' => $quantity, 'unit_price' => $price, 'amount' => $quantity * $price, 'tax_rate' => $rate, 'tax_amount' => (int) round($quantity * $price * $rate / 100)]);
    }
    $invoice->calculateTotals();
    $invoice->save();
    app(InvoiceService::class)->recogniseRevenue($invoice);
    $invoice->markAsSent();

    return $invoice->fresh('items');
}

/** A payment a gateway took for an invoice, the way a gateway's webhook leaves it. */
function ledgerGatewayPayment(Invoice $invoice, int $amount, ?string $reference = null): Gateway
{
    $reference ??= 'pay_' . Str::random(10);
    $gateway = Gateway::firstOrCreate(['company_uuid' => $invoice->company_uuid, 'driver' => 'fake'], ['name' => 'Fake Pay', 'status' => 'active', 'config' => [], 'is_sandbox' => true]);
    GatewayTransaction::create(['company_uuid' => $invoice->company_uuid, 'gateway_uuid' => $gateway->uuid, 'gateway_reference_id' => $reference, 'type' => 'purchase', 'event_type' => GatewayResponse::EVENT_PAYMENT_SUCCEEDED, 'amount' => $amount, 'currency' => $invoice->currency, 'status' => 'succeeded', 'raw_response' => ['invoice_uuid' => $invoice->uuid]]);
    app(InvoiceService::class)->recordPayment($invoice, $amount, ['payment_method' => 'fake', 'reference' => $reference, 'origin' => 'gateway']);

    return $gateway;
}

/** What the journals of a company say, shortest form: `[type, debit code, credit code, amount]`. */
function ledgerJournals(string $company, ?string $type = null): array
{
    $codes = Account::where('company_uuid', $company)->pluck('code', 'uuid');

    return Journal::where('company_uuid', $company)->when($type, fn ($query) => $query->where('type', $type))->orderBy('id')->get()->map(fn ($journal) => [$journal->type, $codes[$journal->debit_account_uuid] ?? null, $codes[$journal->credit_account_uuid] ?? null, (int) $journal->amount])->all();
}

/** The balance of an account of a company from its journals: debits less credits. */
function ledgerBalance(string $company, string $code): int
{
    $uuid = Account::where('company_uuid', $company)->where('code', $code)->value('uuid');

    return (int) Journal::where('company_uuid', $company)->where('debit_account_uuid', $uuid)->sum('amount') - (int) Journal::where('company_uuid', $company)->where('credit_account_uuid', $uuid)->sum('amount');
}
