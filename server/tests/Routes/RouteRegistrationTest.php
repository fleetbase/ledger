<?php

use Fleetbase\TestSupport\RouteRegistrar;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;

test('Ledger registers public API internal resource action settings search and report routes', function () {
    RouteRegistrar::reset();
    Facade::clearResolvedInstance('router');
    Container::getInstance()->instance('router', new RouteRegistrar());

    require __DIR__ . '/../../src/routes.php';

    $routes     = RouteRegistrar::$routes;
    $signatures = array_map(
        fn (array $route): string => implode('|', [
            $route[0],
            $route[1],
            is_string($route[2]) ? $route[2] : '',
        ]),
        $routes
    );

    expect($routes)->toHaveCount(124)
        ->and($signatures)->toContain(
            'POST|webhooks/{driver}|WebhookController@handle',
            'GET|accounting/{provider}/callback|Public\AccountingCallbackController@handle',
            'POST|accounting/{provider}/webhook|Public\AccountingWebhookController@handle',
            'GET|providers|AccountingSyncController@providers',
            'GET|providers/{provider}/app-credentials|AccountingSyncController@appCredentials',
            'PUT|providers/{provider}/app-credentials|AccountingSyncController@saveAppCredentials',
            'POST|connections/{provider}/connect|AccountingSyncController@connect',
            'POST|connections/{id}/select-tenant|AccountingSyncController@selectTenant',
            'POST|connections/{id}/disconnect|AccountingSyncController@disconnect',
            'POST|connections/{id}/pause|AccountingSyncController@pause',
            'POST|connections/{id}/resume|AccountingSyncController@resume',
            'GET|connections/{id}/settings|AccountingSyncController@settings',
            'PUT|connections/{id}/settings|AccountingSyncController@saveSettings',
            'GET|connections/{id}/mappings|AccountingSyncMappingController@mappings',
            'PUT|connections/{id}/mappings|AccountingSyncMappingController@saveMappings',
            'GET|connections/{id}/reference|AccountingSyncMappingController@reference',
            'POST|connections/{id}/reference/refresh|AccountingSyncMappingController@refreshReference',
            'GET|connections/{id}/jobs|AccountingSyncJobController@jobs',
            'POST|connections/{id}/retry-failed|AccountingSyncJobController@retryFailed',
            'GET|connections/{id}/backfill|AccountingSyncJobController@backfillCount',
            'POST|connections/{id}/backfill|AccountingSyncJobController@backfill',
            'GET|jobs/{id}|AccountingSyncJobController@job',
            'POST|jobs/{id}/retry|AccountingSyncJobController@retry',
            'POST|sync|AccountingSyncJobController@sync',
            'GET|links|AccountingSyncJobController@links',
            'POST|links/{id}/resolve|AccountingSyncJobController@resolveLink',
            'GET|invoices/{public_id}|PublicInvoiceController@show',
            'GET|invoices/{public_id}/pdf|PublicInvoiceController@pdf',
            'GET|invoices/{public_id}/credit-notes/{number}/pdf|PublicInvoiceController@creditNotePdf',
            'GET|orders-to-bill|InvoiceBillingController@ordersToBill',
            'POST|bill-orders|InvoiceBillingController@billOrders',
            'POST|not-billable|InvoiceBillingController@notBillable',
            'POST|send-several|InvoiceBillingController@sendSeveral',
            'POST|pdf-several|InvoiceBillingController@pdfSeveral',
            'POST|send-statement|InvoiceBillingController@sendStatement',
            'GET|aging|InvoiceBillingController@aging',
            'GET|saved-charges|InvoiceBillingController@savedCharges',
            'POST|saved-charges|InvoiceBillingController@saveCharges',
            'POST|{id}/send-receipt|InvoiceBillingController@sendReceipt',
            'GET|{id}/kept-credit|InvoiceBillingController@keptCredit',
            'POST|{id}/use-credit|InvoiceBillingController@useCredit',
            'GET|{id}/activity|invoicesController@activity',
            'GET|credit-notes/{id}/pdf|CreditNoteController@pdf',
            'POST|wallet/topup|Api\v1\WalletApiController@topUp',
            'RESOURCE|accounts|',
            'GET|summary|invoicesController@summary',
            'POST|{id}/record-payment|invoicesController@recordPayment',
            'POST|{id}/void|invoicesController@void',
            'GET|invoices/customer/{customer}/summary|CustomerInvoiceSummaryController@show',
            'GET|invoices/{id}/credit-notes|CreditNoteController@forInvoice',
            'POST|invoices/{id}/credit-notes|CreditNoteController@issue',
            'GET|credit-notes/{id}|CreditNoteController@show',
            'POST|credit-notes/{id}/refund|CreditNoteController@retryRefund',
            'GET|pallet/sales-orders/{id}|PalletController@salesOrder',
            'POST|pallet/sales-orders/{id}/invoice|PalletController@invoiceSalesOrder',
            'GET|payment-methods|SettingController@paymentMethods',
            'POST|{id}/transfer|walletsController@transfer',
            'GET|gateways/drivers|GatewayController@drivers',
            'POST|{id}/register-webhook|gatewaysController@registerWebhook',
            'POST|accounting-settings|SettingController@saveAccountingSettings',
            'GET|driver-cash-settings|DriverCashController@getSettings',
            'POST|driver-cash-settings|DriverCashController@saveSettings',
            'GET|driver-cash|DriverCashController@summary',
            'GET|search|SearchController@search',
            'GET|reports/income-statement|ReportController@incomeStatement',
            'GET|reports/wallet-summary|ReportController@walletSummary',
        );
});

test('Ledger logs requests to its public API and customer invoice routes but not webhooks or internal routes', function () {
    RouteRegistrar::reset();
    Facade::clearResolvedInstance('router');
    Container::getInstance()->instance('router', new RouteRegistrar());

    require __DIR__ . '/../../src/routes.php';

    $middleware = [];
    foreach (RouteRegistrar::$routes as $route) {
        if (is_string($route[2])) {
            $middleware[$route[0] . '|' . $route[1] . '|' . $route[2]] = $route[3] ?? [];
        }
    }

    // The public API's fleetbase.api group runs LogApiRequests
    expect($middleware['POST|wallet/topup|Api\v1\WalletApiController@topUp'])->toBe(['fleetbase.api'])
        ->and($middleware['GET|customers/orders/{id}/invoice|Api\v1\CustomerInvoiceController@forOrder'])->toBe(['fleetbase.api', Fleetbase\FleetOps\Http\Middleware\AuthenticateCustomerToken::class])
        ->and($middleware['POST|invoices/{public_id}/pay|PublicInvoiceController@pay'])->toBe([Fleetbase\Http\Middleware\LogApiRequests::class])
        ->and($middleware['GET|invoices/{public_id}|PublicInvoiceController@show'])->toBe([Fleetbase\Http\Middleware\LogApiRequests::class])
        ->and($middleware['POST|webhooks/{driver}|WebhookController@handle'])->toBe([])
        // The provider's callback carries no session; everything else about accounting sync is behind sign-in.
        ->and($middleware['GET|accounting/{provider}/callback|Public\AccountingCallbackController@handle'])->toBe([])
        // The provider's webhook carries no session either: the provider verifies it, and Intuit sends every company's from a few addresses, so no per-address limit.
        ->and($middleware['POST|accounting/{provider}/webhook|Public\AccountingWebhookController@handle'])->toBe([])
        ->and($middleware['POST|sync|AccountingSyncJobController@sync'])->toBe(['fleetbase.protected'])
        ->and($middleware['PUT|providers/{provider}/app-credentials|AccountingSyncController@saveAppCredentials'])->toBe(['fleetbase.protected'])
        ->and($middleware['GET|gateways/drivers|GatewayController@drivers'])->toBe(['fleetbase.protected']);
});
