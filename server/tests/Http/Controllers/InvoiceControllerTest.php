<?php

use Fleetbase\Ledger\DTO\GatewayResponse;
use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\InvoiceController;
use Fleetbase\Ledger\Models\InvoiceActivity;
use Fleetbase\Ledger\Models\InvoiceItem;
use Fleetbase\Ledger\Notifications\RefundUriAvailable;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Services\TemplateRenderService;
use Fleetbase\TestSupport\EventRecorder;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

require_once __DIR__ . '/InvoiceControllerSupport.php';

beforeEach(function () {
    bootInvoiceControllerDatabase();
});

test('invoice creation hook synchronizes items totals revenue and automatic delivery', function () {
    $service = new InvoiceControllerServiceSpy();
    Container::getInstance()->instance(InvoiceService::class, $service);
    $invoice    = invoiceControllerInvoice();
    $controller = new InvoiceController();

    $controller->onAfterCreate(invoiceControllerRequest(), $invoice, [
        'items' => [
            ['description' => 'Freight', 'quantity' => 2, 'unit_price' => 400, 'tax_rate' => 10],
            ['description' => 'Handling', 'quantity' => 1, 'unit_price' => 100, 'tax_rate' => 0],
        ],
    ]);
    $invoice->refresh();

    expect($invoice->items)->toHaveCount(2)
        ->and($invoice->subtotal)->toBe(900)
        ->and($invoice->tax)->toBe(80)
        ->and($invoice->total_amount)->toBe(980)
        ->and($invoice->balance)->toBe(980)
        ->and($service->calls)->toBe([
            ['recogniseRevenue', $invoice->uuid, 980],
            ['autoSendOnCreation', $invoice->uuid],
        ]);
});

test('invoice update hook updates creates and removes nested items deterministically', function () {
    $invoice  = invoiceControllerInvoice();
    $existing = new InvoiceItem([
        'invoice_uuid' => $invoice->uuid,
        'description'  => 'Old freight',
        'quantity'     => 1,
        'unit_price'   => 100,
        'tax_rate'     => 0,
    ]);
    $existing->calculateAmount();
    $existing->save();
    $removed = new InvoiceItem([
        'invoice_uuid' => $invoice->uuid,
        'description'  => 'Remove me',
        'quantity'     => 1,
        'unit_price'   => 50,
        'tax_rate'     => 0,
    ]);
    $removed->calculateAmount();
    $removed->save();

    (new InvoiceController())->onAfterUpdate(invoiceControllerRequest(), $invoice, [
        'items' => [
            [
                'uuid'        => $existing->uuid,
                'description' => 'Updated freight',
                'quantity'    => 3,
                'unit_price'  => 200,
                'tax_rate'    => 5,
            ],
            [
                'uuid'        => '_new_browser-id',
                'description' => 'New surcharge',
                'quantity'    => 1,
                'unit_price'  => 75,
            ],
            [
                'uuid'        => '_tmp_editor-id',
                'description' => 'New handling',
                'quantity'    => 2,
                'unit_price'  => 25,
            ],
        ],
    ]);
    $invoice->refresh();
    $items = $invoice->items()->orderBy('description')->get();

    expect($items)->toHaveCount(3)
        ->and($items->pluck('description')->all())->toBe(['New handling', 'New surcharge', 'Updated freight'])
        ->and($items->firstWhere('description', 'Updated freight')->amount)->toBe(600)
        ->and($items->firstWhere('description', 'Updated freight')->tax_amount)->toBe(30)
        ->and(InvoiceItem::withTrashed()->find($removed->uuid)->trashed())->toBeTrue()
        ->and($invoice->total_amount)->toBe(755);
});

test('invoice item synchronization rejects missing descriptions and ignores non-array payloads', function () {
    $invoice    = invoiceControllerInvoice();
    $controller = new InvoiceController();

    expect(fn () => $controller->onAfterUpdate(invoiceControllerRequest(), $invoice, [
        'items' => [['description' => '']],
    ]))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class, 'Line item 1');

    $controller->onAfterUpdate(invoiceControllerRequest(), $invoice, ['items' => 'invalid']);
    expect($invoice->items()->count())->toBe(0);
});

test('recording and marking invoice payments honor tenant lookup and response state', function () {
    $service = new InvoiceControllerServiceSpy();
    Container::getInstance()->instance(InvoiceService::class, $service);
    Container::getInstance()->instance('request', Request::create('/internal'));
    $invoice = invoiceControllerInvoice([
        'status'       => 'sent',
        'total_amount' => 1000,
        'amount_paid'  => 0,
        'balance'      => 1000,
    ]);
    $controller = new InvoiceController();

    $resource = $controller->recordPayment($invoice->public_id, invoiceControllerRequest([
        'amount'         => 400,
        'payment_method' => 'bank',
        'reference'      => 'BANK-1',
    ]));
    $resolved = $resource->resolve();

    expect($resolved['status'])->toBe('partial')
        ->and($service->calls[0])->toBe([
            'recordPayment',
            $invoice->uuid,
            400,
            ['payment_method' => 'bank', 'reference' => 'BANK-1', 'paid_at' => null, 'origin' => 'manual'],
        ]);

    $marked = $controller->markAsSent($invoice->uuid, invoiceControllerRequest());
    expect($marked->resource->status)->toBe('sent')
        ->and($marked->resource->sent_at)->not->toBeNull();
});

test('the creation and update hooks announce the invoice once its lines and totals are saved', function () {
    Container::getInstance()->instance(InvoiceService::class, new InvoiceControllerServiceSpy());
    $invoice    = invoiceControllerInvoice();
    $controller = new InvoiceController();
    $saved      = fn () => array_values(array_filter(EventRecorder::$events, fn ($event) => $event instanceof InvoiceSaved));

    EventRecorder::reset();
    $controller->onAfterCreate(invoiceControllerRequest(), $invoice, [
        'items' => [['description' => 'Freight', 'quantity' => 1, 'unit_price' => 500, 'tax_rate' => 0]],
    ]);

    expect($saved())->toHaveCount(1)
        ->and($saved()[0]->created)->toBeTrue()
        ->and($saved()[0]->invoice->total_amount)->toBe(500);

    EventRecorder::reset();
    $controller->onAfterUpdate(invoiceControllerRequest(), $invoice, [
        'items' => [['description' => 'Freight', 'quantity' => 2, 'unit_price' => 500, 'tax_rate' => 0]],
    ]);

    expect($saved())->toHaveCount(1)
        ->and($saved()[0]->created)->toBeFalse()
        ->and($saved()[0]->invoice->total_amount)->toBe(1000);
});

test('voiding through the API voids open invoices and explains why others cannot be', function () {
    Container::getInstance()->instance(InvoiceService::class, new InvoiceControllerServiceSpy());
    Container::getInstance()->instance('request', Request::create('/internal'));
    $controller = new InvoiceController();
    $open       = invoiceControllerInvoice(['status' => 'sent', 'total_amount' => 900, 'balance' => 900]);
    $paid       = invoiceControllerInvoice(['status' => 'paid', 'total_amount' => 900, 'amount_paid' => 900]);

    $resource = $controller->void($open->public_id, invoiceControllerRequest(['reason' => 'Raised twice']));

    expect($resource->resource->status)->toBe('void')
        ->and($resource->resource->getMeta('void_reason'))->toBe('Raised twice')
        ->and($open->fresh()->status)->toBe('void');

    // With no reason given, it was the person in the console.
    $second = invoiceControllerInvoice(['status' => 'draft']);
    expect($controller->void($second->uuid, invoiceControllerRequest())->resource->getMeta('void_reason'))->toBe('user');

    $refused = $controller->void($paid->uuid, invoiceControllerRequest());
    expect($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true))->toBe(['error' => 'An invoice with payments cannot be voided. Refund it instead.'])
        ->and($paid->fresh()->status)->toBe('paid');
});

test('invoice sending maps service validation failures and successful delivery', function () {
    $service = new InvoiceControllerServiceSpy();
    Container::getInstance()->instance(InvoiceService::class, $service);
    Container::getInstance()->instance('request', Request::create('/internal'));
    $invoice    = invoiceControllerInvoice(['status' => 'draft']);
    $controller = new InvoiceController();

    $service->sendException = new InvalidArgumentException('Customer email is missing.');
    $failed                 = $controller->send($invoice->uuid, invoiceControllerRequest());
    expect($failed->getStatusCode())->toBe(422)
        ->and($failed->getData(true)['error'])->toBe('Customer email is missing.');

    $service->sendException = null;
    $sent                   = $controller->send($invoice->public_id, invoiceControllerRequest());
    expect($sent->resource->status)->toBe('sent');
});

test('refund options aggregate payment references prior refunds and Taler customer action', function () {
    $gateway = invoiceControllerGateway();
    $invoice = invoiceControllerInvoice([
        'status'       => 'paid',
        'total_amount' => 1000,
        'amount_paid'  => 1000,
        'balance'      => 0,
        'meta'         => [
            'refunded_amount'                      => 200,
            'last_refund_gateway_transaction_uuid' => 'gateway-refund',
        ],
    ]);
    Capsule::table('transactions')->insert([
        'uuid'         => 'core-invoice-payment',
        'public_id'    => 'transaction_payment',
        'company_uuid' => $invoice->company_uuid,
        'context_uuid' => $invoice->uuid,
        'type'         => 'invoice_payment',
        'reference'    => 'provider-payment',
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);
    Capsule::table('transactions')->insert([
        'uuid'         => 'core-refund-transaction',
        'public_id'    => 'transaction_refund',
        'company_uuid' => $invoice->company_uuid,
        'context_uuid' => $invoice->uuid,
        'type'         => 'gateway_refund',
        'reference'    => 'core-linked-refund',
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'uuid'                 => 'gateway-purchase',
        'gateway_reference_id' => 'provider-payment',
        'amount'               => 1000,
        'raw_response'         => ['invoice_uuid' => $invoice->uuid],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'uuid'                 => 'gateway-purchase-duplicate',
        'gateway_reference_id' => 'provider-payment',
        'type'                 => 'webhook_event',
        'amount'               => 1000,
        'raw_response'         => ['data' => ['invoice_uuid' => $invoice->uuid]],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'uuid'                 => 'gateway-refund',
        'gateway_reference_id' => 'refund-reference',
        'type'                 => 'refund',
        'amount'               => 300,
        'refund_status'        => 'pending_wallet_acceptance',
        'raw_response'         => [
            'metadata'                      => ['invoice_uuid' => $invoice->uuid],
            'original_gateway_reference_id' => 'provider-payment',
            'data'                          => [
                'wallet_status'    => 'pending',
                'taler_refund_uri' => 'taler://refund/demo',
            ],
        ],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'uuid'                 => 'core-linked-refund',
        'gateway_reference_id' => 'unrelated-provider-reference',
        'type'                 => 'refund',
        'amount'               => 25,
        'raw_response'         => [],
    ]);
    Container::getInstance()->instance('request', Request::create('/internal'));

    $data = (new InvoiceController())->refundOptions($invoice->public_id, invoiceControllerRequest())->getData(true);

    expect($data['invoice'])->toMatchArray([
        'refunded_amount'             => 200,
        'remaining_refundable_amount' => 800,
    ])->and($data['options'])->toHaveCount(1)
        ->and($data['options'][0])->toMatchArray([
            'gateway_transaction_id'   => 'provider-payment',
            'amount'                   => 1000,
            'refunded_amount'          => 300,
            'refundable_amount'        => 700,
            'requires_customer_action' => true,
        ])->and($data['refunds'])->toHaveCount(2)
        ->and(collect($data['refunds'])->firstWhere('uuid', 'gateway-refund')['taler_refund_uri'])
        ->toBe('taler://refund/demo')
        ->and(collect($data['refunds'])->firstWhere('uuid', 'gateway-refund')['refund_handoff_url'])
        ->toContain('taler-refund');
});

test('refund options reject terminal invoices exhausted balances and exhausted gateway payments', function () {
    $gateway    = invoiceControllerGateway('cash');
    $controller = new InvoiceController();

    foreach (['draft', 'void', 'cancelled', 'refunded'] as $status) {
        $invoice = invoiceControllerInvoice([
            'status'       => $status,
            'amount_paid'  => 1000,
            'total_amount' => 1000,
            'meta'         => [],
        ]);
        expect($controller->refundOptions($invoice->uuid, invoiceControllerRequest())->getData(true)['options'])->toBe([]);
    }

    $exhausted = invoiceControllerInvoice([
        'status'       => 'paid',
        'amount_paid'  => 500,
        'total_amount' => 500,
        'meta'         => ['refunded_amount' => 500],
    ]);
    expect($controller->refundOptions($exhausted->uuid, invoiceControllerRequest())->getData(true)['options'])->toBe([]);

    $invoice = invoiceControllerInvoice([
        'status'       => 'paid',
        'amount_paid'  => 500,
        'total_amount' => 500,
        'meta'         => [],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'gateway_reference_id' => 'cash-payment',
        'amount'               => 500,
        'raw_response'         => ['invoice_uuid' => $invoice->uuid],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'gateway_reference_id' => 'cash-payment',
        'type'                 => 'refund',
        'amount'               => 500,
        'raw_response'         => [
            'invoice_uuid'                  => $invoice->uuid,
            'original_gateway_reference_id' => 'cash-payment',
        ],
    ]);
    expect($controller->refundOptions($invoice->uuid, invoiceControllerRequest())->getData(true)['options'])->toBe([]);
});

test('invoice refunds enforce selected payment and maximum amount contracts', function () {
    $gateway = invoiceControllerGateway('cash');
    $invoice = invoiceControllerInvoice([
        'status'       => 'paid',
        'total_amount' => 1000,
        'amount_paid'  => 1000,
        'balance'      => 0,
        'meta'         => ['refunded_amount' => 200],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'gateway_reference_id' => 'cash-payment',
        'amount'               => 600,
        'raw_response'         => ['invoice_uuid' => $invoice->uuid],
    ]);
    $payment           = new InvoiceControllerPaymentService();
    $payment->response = GatewayResponse::success(
        'refund-provider',
        GatewayResponse::EVENT_REFUND_PROCESSED,
        'Refunded',
        400,
        'USD',
        data: ['receipt' => 'refund-receipt'],
    );
    $controller = new InvoiceController();

    $invalid = $controller->refund($invoice->uuid, invoiceControllerRequest([
        'gateway_transaction_id' => 'unknown-payment',
        'amount'                 => 100,
    ]), $payment);
    expect($invalid->getStatusCode())->toBe(422)
        ->and($invalid->getData(true)['error'])->toContain('cannot be refunded');

    $excessive = $controller->refund($invoice->uuid, invoiceControllerRequest([
        'gateway_transaction_id' => 'cash-payment',
        'amount'                 => 601,
    ]), $payment);
    expect($excessive->getStatusCode())->toBe(422)
        ->and($excessive->getData(true)['remaining_refundable_amount'])->toBe(600);
});

test('invoice refunds classify partial and full requests and map provider responses', function () {
    $gateway = invoiceControllerGateway('cash');
    $invoice = invoiceControllerInvoice([
        'status'       => 'paid',
        'total_amount' => 1000,
        'amount_paid'  => 1000,
        'balance'      => 0,
        'meta'         => ['refunded_amount' => 200],
    ]);
    invoiceControllerGatewayTransaction($gateway, [
        'gateway_reference_id' => 'cash-payment',
        'amount'               => 1000,
        'raw_response'         => ['invoice_uuid' => $invoice->uuid],
    ]);
    $payment           = new InvoiceControllerPaymentService();
    $payment->response = GatewayResponse::success(
        'refund-partial',
        GatewayResponse::EVENT_REFUND_PROCESSED,
        'Refund approved',
        300,
        'USD',
        data: ['provider' => 'cash'],
    );
    Container::getInstance()->instance('request', Request::create('/internal'));
    $controller = new InvoiceController();

    $partial = $controller->refund($invoice->uuid, invoiceControllerRequest([
        'gateway_transaction_id' => 'cash-payment',
        'amount'                 => 300,
        'reason'                 => 'Partial service failure',
    ]), $payment);
    [, $request] = $payment->calls[0];

    expect($partial->getStatusCode())->toBe(200)
        ->and($partial->getData(true)['refund_kind'])->toBe('partial')
        ->and($request->gatewayTransactionId)->toBe('cash-payment')
        ->and($request->invoiceUuid)->toBe($invoice->uuid)
        ->and($request->metadata)->toMatchArray([
            'refund_kind'  => 'partial',
            'invoice_uuid' => $invoice->uuid,
        ]);

    $payment->response = GatewayResponse::failure(
        'refund-full',
        GatewayResponse::EVENT_REFUND_FAILED,
        'Provider rejected refund',
    );
    $full = $controller->refund($invoice->uuid, invoiceControllerRequest([
        'gateway_transaction_id' => 'cash-payment',
        'amount'                 => 800,
    ]), $payment);
    expect($full->getStatusCode())->toBe(422)
        ->and($full->getData(true)['refund_kind'])->toBe('full');
});

test('refund URI delivery validates URI and customer email fallbacks before notifying', function () {
    Notification::fake();
    $notificationFake = Notification::getFacadeRoot();
    Container::getInstance()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $notificationFake);
    $gateway = invoiceControllerGateway();
    Capsule::table('customers')->insert([
        'uuid'       => 'customer-refund-email',
        'name'       => 'Refund Customer',
        'email'      => 'customer@example.test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $invoice = invoiceControllerInvoice([
        'customer_uuid' => 'customer-refund-email',
        'customer_type' => Fleetbase\Models\Customer::class,
        'status'        => 'refund_pending',
        'amount_paid'   => 1000,
        'total_amount'  => 1000,
    ]);
    $withoutUri = invoiceControllerGatewayTransaction($gateway, [
        'type'         => 'refund',
        'raw_response' => ['invoice_uuid' => $invoice->uuid],
    ]);
    $controller = new InvoiceController();

    $missing = $controller->sendRefundUri(
        $invoice->uuid,
        $withoutUri->uuid,
        invoiceControllerRequest(),
    );
    expect($missing->getStatusCode())->toBe(422)
        ->and($missing->getData(true)['error'])->toContain('does not have');

    $refund = invoiceControllerGatewayTransaction($gateway, [
        'type'          => 'refund',
        'refund_status' => 'pending_wallet_acceptance',
        'raw_response'  => [
            'data' => [
                'invoice_uuid' => $invoice->uuid,
                'refund_url'   => 'taler://refund/customer',
            ],
        ],
    ]);
    $sent = $controller->sendRefundUri($invoice->public_id, $refund->public_id, invoiceControllerRequest());

    expect($sent->getStatusCode())->toBe(200)
        ->and($sent->getData(true)['sent_to'])->toBe('customer@example.test')
        ->and($sent->getData(true)['refund']['taler_refund_uri'])->toBe('taler://refund/customer');
    Notification::assertSentOnDemand(RefundUriAvailable::class);

    $override = $controller->sendRefundUri($invoice->uuid, $refund->gateway_reference_id, invoiceControllerRequest([
        'email' => 'override@example.test',
    ]));
    expect($override->getData(true)['sent_to'])->toBe('override@example.test');
});

test('refund URI delivery reports invoices without a reachable customer address', function () {
    $gateway = invoiceControllerGateway();
    $invoice = invoiceControllerInvoice(['status' => 'refund_pending']);
    $refund  = invoiceControllerGatewayTransaction($gateway, [
        'type'         => 'refund',
        'raw_response' => [
            'metadata'         => ['invoice_uuid' => $invoice->uuid],
            'taler_refund_uri' => 'taler://refund/no-email',
        ],
    ]);

    $response = (new InvoiceController())->sendRefundUri(
        $invoice->uuid,
        $refund->uuid,
        invoiceControllerRequest(),
    );

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true)['error'])->toContain('valid email');
});

test('manual refund verification maps accepted and error results with refreshed resources', function () {
    $gateway = invoiceControllerGateway();
    $invoice = invoiceControllerInvoice([
        'status'       => 'refund_pending',
        'amount_paid'  => 1000,
        'total_amount' => 1000,
    ]);
    $refund = invoiceControllerGatewayTransaction($gateway, [
        'type'         => 'refund',
        'raw_response' => [
            'invoice_uuid' => $invoice->uuid,
            'refund_url'   => 'taler://refund/verify',
        ],
    ]);
    Container::getInstance()->instance('request', Request::create('/internal'));
    $verifier         = new InvoiceControllerVerifier();
    $verifier->result = ['status' => 'accepted', 'message' => 'Wallet accepted refund'];
    $controller       = new InvoiceController();

    $accepted = $controller->verifyRefundStatus($invoice->uuid, $refund->public_id, $verifier);
    expect($accepted->getStatusCode())->toBe(200)
        ->and($accepted->getData(true)['ok'])->toBeTrue()
        ->and($accepted->getData(true)['result']['status'])->toBe('accepted')
        ->and($verifier->calls)->toBe([$refund->uuid]);

    $verifier->result = ['status' => 'error', 'message' => 'Merchant unavailable'];
    $error            = $controller->verifyRefundStatus($invoice->uuid, $refund->uuid, $verifier);
    expect($error->getStatusCode())->toBe(422)
        ->and($error->getData(true)['ok'])->toBeFalse();
});

test('invoice preview normalizes legacy template contexts without persisting changes', function () {
    $template = invoiceControllerTemplate('ledger-invoice');
    $invoice  = invoiceControllerInvoice(['template_uuid' => $template->uuid]);
    $renderer = new InvoiceControllerTemplateRenderer();
    Container::getInstance()->instance(TemplateRenderService::class, $renderer);
    $controller = new InvoiceController();

    $response = $controller->preview($invoice->uuid, invoiceControllerRequest());

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['html'])->toBe('<article>Rendered invoice</article>')
        ->and($renderer->calls[0])->toBe(['html', 'invoice', $invoice->uuid])
        ->and($template->fresh()->context_type)->toBe('ledger-invoice');

    $canonical        = invoiceControllerTemplate('invoice');
    $canonicalInvoice = invoiceControllerInvoice(['template_uuid' => $canonical->uuid]);
    $controller->preview($canonicalInvoice->uuid, invoiceControllerRequest());
    expect($renderer->calls[1])->toBe(['html', 'invoice', $canonicalInvoice->uuid]);
});

test('invoice previews need a template, a PDF does not, and filenames are honored', function () {
    $invoice    = invoiceControllerInvoice(['number' => 'INV-PDF']);
    $controller = new InvoiceController();

    expect($controller->preview($invoice->uuid, invoiceControllerRequest())->getStatusCode())->toBe(422);

    config()->set('money.isoCurrenciesPath', dirname((new ReflectionClass(Money\Currencies\ISOCurrencies::class))->getFileName(), 3) . '/resources/currency.php');
    invoiceControllerCompanyTables();
    $written = invoiceControllerPdfWriter();
    $plain   = $controller->renderPdf($invoice->uuid, invoiceControllerRequest());
    expect($plain->headers->get('Content-Disposition'))->toContain('invoice-INV-PDF.pdf')
        ->and($written->html)->toBe('ledger::pdf.invoice INV-PDF')
        ->and($written->paper)->toBe('a4');

    $template               = invoiceControllerTemplate();
    $invoice->template_uuid = $template->uuid;
    $invoice->save();
    $renderer = new InvoiceControllerTemplateRenderer();
    Container::getInstance()->instance(TemplateRenderService::class, $renderer);

    $default = $controller->renderPdf($invoice->uuid, invoiceControllerRequest());
    expect($default->headers->get('Content-Disposition'))->toContain('invoice-INV-PDF.pdf');

    $custom = $controller->renderPdf($invoice->uuid, invoiceControllerRequest(['filename' => 'custom-refund-invoice']));
    expect($custom->headers->get('Content-Disposition'))->toContain('custom-refund-invoice.pdf')
        ->and($renderer->calls)->toHaveCount(2)
        ->and($written->html)->toContain('Rendered invoice');
});

test('order conversion is tenant scoped and delegates invoice construction', function () {
    Capsule::table('orders')->insert([
        'uuid'          => 'order-for-invoice',
        'public_id'     => 'order_public',
        '_key'          => 'console',
        'company_uuid'  => 'company-invoice-controller',
        'customer_uuid' => null,
        'customer_type' => null,
        'meta'          => json_encode([]),
        'created_at'    => now(),
        'updated_at'    => now(),
    ]);
    $service = new InvoiceControllerServiceSpy();
    Container::getInstance()->instance(InvoiceService::class, $service);
    Container::getInstance()->instance('request', Request::create('/internal'));

    $resource = (new InvoiceController())->createFromOrder(invoiceControllerRequest([
        'order_uuid' => 'order-for-invoice',
    ]));

    expect($resource->resource->order_uuid)->toBe('order-for-invoice')
        ->and($service->calls)->toBe([['createFromOrder', 'order-for-invoice']]);
});

test('invoice transaction listing builds both direct and contextual relationship queries', function () {
    $controller    = new InvoiceController();
    $withoutDirect = invoiceControllerInvoice(['transaction_uuid' => null]);
    $request       = invoiceControllerRequest(['sort' => 'created_at', 'limit' => 10]);
    Container::getInstance()->instance('request', $request);

    $ascending = $controller->transactions($withoutDirect->uuid, $request);
    expect($ascending->resource)->toHaveCount(0);

    $withDirect        = invoiceControllerInvoice(['transaction_uuid' => 'direct-transaction']);
    $descendingRequest = invoiceControllerRequest(['sort' => '-created_at']);
    Container::getInstance()->instance('request', $descendingRequest);
    $descending = $controller->transactions($withDirect->public_id, $descendingRequest);
    expect($descending->resource)->toHaveCount(0);
});

test('the invoices summary totals outstanding, overdue and paid in the period for the company', function () {
    Carbon\Carbon::setTestNow('2026-11-20 10:00:00');
    invoiceControllerInvoice(['status' => 'sent', 'balance' => 3161, 'due_date' => '2026-12-15']);
    invoiceControllerInvoice(['status' => 'overdue', 'balance' => 8820, 'due_date' => '2026-11-18']);
    invoiceControllerInvoice(['status' => 'viewed', 'balance' => 4790, 'due_date' => '2026-11-15']);
    invoiceControllerInvoice(['status' => 'paid', 'balance' => 0, 'amount_paid' => 14250, 'paid_at' => '2026-11-12 09:00:00']);
    invoiceControllerInvoice(['status' => 'paid', 'balance' => 0, 'amount_paid' => 999, 'paid_at' => '2026-10-30 09:00:00']);
    invoiceControllerInvoice(['status' => 'partial', 'balance' => 7000, 'due_date' => '2026-11-27']);
    invoiceControllerInvoice(['status' => 'draft', 'balance' => 5600, 'total_amount' => 5600]);
    invoiceControllerInvoice(['status' => 'draft', 'balance' => 900, 'total_amount' => 900, 'currency' => 'SGD', 'created_at' => '2026-01-01 00:00:00']);
    invoiceControllerInvoice(['status' => 'sent', 'balance' => 7000, 'company_uuid' => 'another-company']);

    $controller = new InvoiceController();
    $month      = $controller->summary(Request::create('/invoices/summary'))->getData(true);
    $october    = $controller->summary(Request::create('/invoices/summary', 'GET', ['start' => '2026-10-01', 'end' => '2026-10-31']))->getData(true);

    expect($month)->toBe([
        'currency'          => $month['currency'],
        'outstanding'       => 23771,
        'outstanding_count' => 4,
        'overdue'           => 13610,
        'overdue_count'     => 2,
        'due_soon'          => 7000,
        'due_soon_count'    => 1,
        'drafts'            => 5600,
        'drafts_count'      => 2,
        'paid'              => 14250,
        'paid_count'        => 1,
        'other_currencies'  => ['outstanding' => 0, 'overdue' => 0, 'due_soon' => 0, 'drafts' => 1, 'paid' => 0],
        'period'            => ['start' => '2026-11-01', 'end' => '2026-11-30'],
    ])
        ->and($october['paid'])->toBe(999)
        ->and($october['period'])->toBe(['start' => '2026-10-01', 'end' => '2026-10-31']);

    Carbon\Carbon::setTestNow();
});

test('an invoice can be changed until a payment arrives', function () {
    $controller = new InvoiceController();
    $open       = invoiceControllerInvoice(['status' => 'sent', 'amount_paid' => 0]);
    $partial    = invoiceControllerInvoice(['status' => 'partial', 'amount_paid' => 500]);

    expect($controller->onBeforeUpdate(new Request(), $open, []))->toBeNull()
        ->and($controller->onBeforeUpdate(new Request(), $partial, [])->getStatusCode())->toBe(422);
});

test('the overdue filter also finds open invoices past their due date', function () {
    Carbon\Carbon::setTestNow('2026-11-20 10:00:00');
    $marked = invoiceControllerInvoice(['status' => 'overdue', 'due_date' => '2026-11-10']);
    $late   = invoiceControllerInvoice(['status' => 'viewed', 'due_date' => '2026-11-15']);
    invoiceControllerInvoice(['status' => 'viewed', 'due_date' => '2026-12-15']);
    invoiceControllerInvoice(['status' => 'draft', 'due_date' => '2026-11-15']);

    expect(Fleetbase\Ledger\Models\Invoice::overdue()->pluck('uuid')->sort()->values()->all())
        ->toBe(collect([$marked->uuid, $late->uuid])->sort()->values()->all());

    Carbon\Carbon::setTestNow();
});

test('the emails of an invoice are kept: to whom, by whom, and whether reminders follow it', function () {
    invoiceControllerActivityTable();
    $invoice = invoiceControllerInvoice(['status' => 'sent']);
    InvoiceActivity::note($invoice, InvoiceActivity::REMINDED, ['to' => 'books@example.test', 'cc' => ['boss@example.test']]);

    $answer = (new InvoiceController())->activity($invoice->public_id)->getData(true);
    expect($answer['activity'])->toHaveCount(1)
        ->and($answer['activity'][0])->toMatchArray(['event' => 'reminded', 'to' => 'books@example.test', 'cc' => ['boss@example.test'], 'by' => null])
        ->and($answer['is_followed'])->toBeFalse();
});

/* Laravel's report() is not in the harness: what was reported is kept for the test to read. */
if (!function_exists('report')) {
    function report($exception): void
    {
        $GLOBALS['ledger_reported'][] = $exception;
    }
}

/* Nobody is signed in to the harness's guard: the session says who asks. */
if (!function_exists('auth')) {
    function auth(): object
    {
        return new class {
            public function user(): mixed
            {
                return null;
            }
        };
    }
}

test('a line can name an order of the invoice\'s company, and an order of another company is left off', function () {
    Capsule::schema()->table('ledger_invoice_items', fn ($table) => $table->string('order_uuid')->nullable());
    Capsule::table('orders')->insert([['uuid' => 'order-own', 'company_uuid' => 'company-invoice-controller'], ['uuid' => 'order-other', 'company_uuid' => 'another-company']]);
    $invoice  = invoiceControllerInvoice();
    $existing = new InvoiceItem(['invoice_uuid' => $invoice->uuid, 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 100, 'tax_rate' => 0]);
    $existing->calculateAmount();
    $existing->save();

    (new InvoiceController())->onAfterUpdate(invoiceControllerRequest(), $invoice, ['items' => [
        ['uuid' => $existing->uuid, 'description' => 'Freight', 'quantity' => 1, 'unit_price' => 100, 'order_uuid' => 'order-own'],
        ['description' => 'Waiting', 'quantity' => 1, 'unit_price' => 50, 'order_uuid' => 'order-own'],
        ['description' => 'Somebody else\'s', 'quantity' => 1, 'unit_price' => 10, 'order_uuid' => 'order-other'],
    ]]);

    expect($invoice->items()->orderBy('description')->pluck('order_uuid', 'description')->all())->toBe(['Freight' => 'order-own', "Somebody else's" => null, 'Waiting' => 'order-own']);
});

test('a payment can email its receipt, and the answer says where it went or why it did not', function () {
    $service = new class extends InvoiceControllerServiceSpy {
        public array $answers = [];

        public function sendReceipt(Fleetbase\Ledger\Models\Invoice $invoice, ?string $to = null, $payment = null, ?string $userUuid = null): string
        {
            $answer = array_shift($this->answers);
            if ($answer instanceof Throwable) {
                throw $answer;
            }

            return $answer;
        }
    };
    $service->answers = ['ada@example.test', new InvalidArgumentException('This customer has no email address to send a receipt to.'), new RuntimeException('Mail is down.')];
    Container::getInstance()->instance(InvoiceService::class, $service);
    Container::getInstance()->instance('request', Request::create('/internal'));
    $invoice    = invoiceControllerInvoice(['status' => 'sent', 'total_amount' => 1000, 'amount_paid' => 0, 'balance' => 1000]);
    $controller = new InvoiceController();
    $pay        = fn () => $controller->recordPayment($invoice->uuid, invoiceControllerRequest(['amount' => 100, 'email_receipt' => true]))->additional;

    expect($pay())->toBe(['receipt' => ['sent_to' => 'ada@example.test']])
        ->and($pay())->toBe(['receipt' => ['error' => 'This customer has no email address to send a receipt to.']])
        ->and($pay())->toBe(['receipt' => ['error' => 'The mail server did not take it.']])
        ->and($controller->recordPayment($invoice->uuid, invoiceControllerRequest(['amount' => 100]))->additional)->toBe([])
        ->and(array_column($service->calls, 0))->toBe(['recordPayment', 'recordPayment', 'recordPayment', 'recordPayment']);
});

test('a test email goes to whoever asks for it, and a mail server that refuses is reported', function () {
    if (!Capsule::schema()->hasTable('users')) {
        Capsule::schema()->create('users', function ($table) {
            $table->string('uuid')->primary();
            $table->string('email')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }
    $service = new InvoiceControllerServiceSpy();
    Container::getInstance()->instance(InvoiceService::class, $service);
    Container::getInstance()->instance('request', Request::create('/internal'));
    $invoice    = invoiceControllerInvoice(['status' => 'draft']);
    $controller = new InvoiceController();

    $asker = new Fleetbase\Models\User();
    $asker->forceFill(['uuid' => 'user-1', 'email' => 'me@example.test']);
    $request = invoiceControllerRequest(['to' => 'customer@example.test', 'test' => true, 'attach_pdf' => true]);
    $request->setUserResolver(fn () => $asker);
    $controller->send($invoice->uuid, $request);
    expect($service->calls[0][2])->toMatchArray(['to' => 'me@example.test', 'test' => true, 'attach_pdf' => true]);

    session(['user' => 'nobody']);
    $nobody = $controller->send($invoice->uuid, invoiceControllerRequest(['test' => true]));
    expect($nobody->getStatusCode())->toBe(422)
        ->and($nobody->getData(true)['error'])->toBe('Your account has no email address to send a test to.');
    session(['user' => null]);

    $GLOBALS['ledger_reported'] = [];
    $service->sendException     = new RuntimeException('Mail is down.');
    $refused                    = $controller->send($invoice->uuid, invoiceControllerRequest());
    expect($refused->getStatusCode())->toBe(502)
        ->and($refused->getData(true)['error'])->toBe('The email was not sent: the mail server did not take it. The invoice is as it was.')
        ->and($GLOBALS['ledger_reported'])->toHaveCount(1);
});
