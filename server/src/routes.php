<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Ledger API Routes
|--------------------------------------------------------------------------
|
| All routes are prefixed with the configured ledger prefix (default: 'ledger')
| and are protected by the 'fleetbase.protected' middleware which requires a
| valid Fleetbase session or API key.
|
*/
Route::prefix(config('ledger.api.routing.prefix', 'ledger'))->namespace('Fleetbase\Ledger\Http\Controllers')->group(
    function ($router) {
        /*
        |--------------------------------------------------------------------------
        | Webhook Routes (Public — No Auth Required)
        |--------------------------------------------------------------------------
        |
        | These routes receive inbound webhook callbacks from payment gateways.
        | They must be publicly accessible (no auth middleware) but each driver
        | performs its own signature verification internally.
        |
        | Route: POST /ledger/webhooks/{driver}
        */
        $router->post('webhooks/{driver}', 'WebhookController@handle');

        /*
        |--------------------------------------------------------------------------
        | Accounting Sync Callback (Public — No Auth Required)
        |--------------------------------------------------------------------------
        |
        | Where an accounting system (Xero, QuickBooks Online, ...) sends the browser
        | back after the user authorises. There is no session: the one-time `state`
        | token it carries says which company and user started the connection.
        |
        | Route: GET /ledger/accounting/{provider}/callback
        */
        $router->get('accounting/{provider}/callback', 'Public\AccountingCallbackController@handle');

        /*
        | Accounting provider webhooks (public: the provider verifies each delivery's signature)
        | Route: POST /ledger/accounting/{provider}/webhook
        | A verified delivery queues a payment pull for the companies it names.
        */
        $router->post('accounting/{provider}/webhook', 'Public\AccountingWebhookController@handle');

        /*
        |--------------------------------------------------------------------------
        | Public Customer Invoice Routes (No Auth Required)
        |--------------------------------------------------------------------------
        |
        | These routes allow customers to view and pay invoices without logging in.
        | They are scoped by the globally-unique invoice public_id / uuid. Writes
        | are logged to the API request logs like the public API's.
        |
        | GET  /ledger/public/invoices/{public_id}
        | GET  /ledger/public/invoices/{public_id}/gateways
        | GET  /ledger/public/invoices/{public_id}/pdf
        | GET  /ledger/public/invoices/{public_id}/credit-notes/{number}/pdf
        | POST /ledger/public/invoices/{public_id}/pay
        */
        $router->prefix('public')->namespace('Public')->middleware([Fleetbase\Http\Middleware\LogApiRequests::class])->group(function ($router) {
            $router->get('invoices/{public_id}', 'PublicInvoiceController@show');
            $router->get('invoices/{public_id}/gateways', 'PublicInvoiceController@gateways');
            $router->get('invoices/{public_id}/pdf', 'PublicInvoiceController@pdf');
            $router->get('invoices/{public_id}/credit-notes/{number}/pdf', 'PublicInvoiceController@creditNotePdf');
            $router->post('invoices/{public_id}/pay', 'PublicInvoiceController@pay');
            $router->get('refunds/{refund_id}', 'PublicInvoiceController@refund');
        });

        /*
        |--------------------------------------------------------------------------
        | Public API Routes (Authenticated via API Key — Customer / Driver facing)
        |--------------------------------------------------------------------------
        */
        $router->prefix(config('ledger.api.routing.version_prefix', 'v1'))->group(
            function ($router) {
                $router->group(
                    ['middleware' => ['fleetbase.api']],
                    function ($router) {
                        $router->get('wallet', 'Api\v1\WalletApiController@getWallet');
                        $router->get('wallet/balance', 'Api\v1\WalletApiController@getBalance');
                        $router->get('wallet/transactions', 'Api\v1\WalletApiController@getTransactions');
                        $router->post('wallet/topup', 'Api\v1\WalletApiController@topUp');
                        $router->group(
                            ['middleware' => [Fleetbase\FleetOps\Http\Middleware\AuthenticateCustomerToken::class]],
                            function ($router) {
                                $router->get('customers/orders/{id}/invoice', 'Api\v1\CustomerInvoiceController@forOrder');
                            }
                        );
                    }
                );
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Internal Routes (Authenticated via Fleetbase Session — Console)
        |--------------------------------------------------------------------------
        */
        $router->prefix(config('ledger.api.routing.internal_prefix', 'int'))->namespace('Internal')->group(
            function ($router) {
                $router->prefix(config('ledger.api.routing.version_prefix', 'v1'))->namespace('v1')->group(
                    function ($router) {
                        $router->group(
                            ['middleware' => ['fleetbase.protected']],
                            function ($router) {
                                // ----------------------------------------------------------------
                                // Chart of Accounts
                                // ----------------------------------------------------------------
                                $router->fleetbaseRoutes(
                                    'accounts',
                                    function ($router, $controller) {
                                        $router->get('{id}/general-ledger', $controller('generalLedger'));
                                        $router->post('{id}/recalculate-balance', $controller('recalculateBalance'));
                                    }
                                );

                                // ----------------------------------------------------------------
                                // Invoices
                                // ----------------------------------------------------------------
                                $router->fleetbaseRoutes(
                                    'invoices',
                                    function ($router, $controller) {
                                        $router->get('summary', $controller('summary'));
                                        $router->get('orders-to-bill', 'InvoiceBillingController@ordersToBill');
                                        $router->post('bill-orders', 'InvoiceBillingController@billOrders');
                                        $router->post('not-billable', 'InvoiceBillingController@notBillable');
                                        $router->post('send-several', 'InvoiceBillingController@sendSeveral');
                                        $router->post('pdf-several', 'InvoiceBillingController@pdfSeveral');
                                        $router->post('send-statement', 'InvoiceBillingController@sendStatement');
                                        $router->get('aging', 'InvoiceBillingController@aging');
                                        $router->get('saved-charges', 'InvoiceBillingController@savedCharges');
                                        $router->post('saved-charges', 'InvoiceBillingController@saveCharges');
                                        $router->post('{id}/send-receipt', 'InvoiceBillingController@sendReceipt');
                                        $router->get('{id}/kept-credit', 'InvoiceBillingController@keptCredit');
                                        $router->post('{id}/use-credit', 'InvoiceBillingController@useCredit');
                                        $router->post('create-from-order', $controller('createFromOrder'));
                                        $router->post('{id}/record-payment', $controller('recordPayment'));
                                        $router->get('{id}/refund-options', $controller('refundOptions'));
                                        $router->post('{id}/refund', $controller('refund'));
                                        $router->post('{id}/refunds/{gatewayTransactionId}/send-refund-uri', $controller('sendRefundUri'));
                                        $router->post('{id}/refunds/{gatewayTransactionId}/verify-status', $controller('verifyRefundStatus'));
                                        $router->get('{id}/transactions', $controller('transactions'));
                                        $router->get('{id}/activity', $controller('activity'));
                                        $router->post('{id}/mark-as-sent', $controller('markAsSent'));
                                        $router->post('{id}/void', $controller('void'));
                                        $router->post('{id}/send', $controller('send'));
                                        $router->post('{id}/preview', $controller('preview'));
                                        $router->post('{id}/render-pdf', $controller('renderPdf'));
                                    }
                                );

                                // ----------------------------------------------------------------
                                // Credit notes (part of an invoice: its permissions guard them)
                                // ----------------------------------------------------------------
                                $router->get('invoices/{id}/credit-notes', 'CreditNoteController@forInvoice');
                                $router->post('invoices/{id}/credit-notes', 'CreditNoteController@issue');
                                $router->get('credit-notes/{id}/pdf', 'CreditNoteController@pdf');
                                $router->get('credit-notes/{id}', 'CreditNoteController@show');
                                $router->post('credit-notes/{id}/refund', 'CreditNoteController@retryRefund');

                                // ----------------------------------------------------------------
                                // Pallet sales orders (answers only where Pallet is installed)
                                // ----------------------------------------------------------------
                                $router->get('pallet/sales-orders/{id}', 'PalletController@salesOrder');
                                $router->post('pallet/sales-orders/{id}/invoice', 'PalletController@invoiceSalesOrder');

                                // A customer's invoices at a glance, for their details in Fleet-Ops
                                $router->get('invoices/customer/{customer}/summary', 'CustomerInvoiceSummaryController@show');

                                // ----------------------------------------------------------------
                                // Journal Entries
                                // ----------------------------------------------------------------
                                $router->fleetbaseRoutes(
                                    'journals',
                                    function ($router, $controller) {
                                        $router->post('manual', $controller('createManual'));
                                    }
                                );

                                // ----------------------------------------------------------------
                                // Wallets
                                // ----------------------------------------------------------------
                                $router->fleetbaseRoutes(
                                    'wallets',
                                    function ($router, $controller) {
                                        $router->post('{id}/transfer', $controller('transfer'));
                                        $router->post('{id}/credit', $controller('credit'));
                                        $router->post('{id}/topup', $controller('topUp'));
                                        $router->post('{id}/payout', $controller('payout'));
                                        $router->post('{id}/freeze', $controller('freeze'));
                                        $router->post('{id}/unfreeze', $controller('unfreeze'));
                                        $router->post('{id}/recalculate', $controller('recalculate'));
                                        $router->get('{id}/transactions', $controller('getTransactions'));
                                    }
                                );

                                // ----------------------------------------------------------------
                                // Transactions (core-api Transaction records — read-only)
                                // ----------------------------------------------------------------
                                $router->fleetbaseRoutes('transactions');

                                // ----------------------------------------------------------------
                                // Payment Gateways
                                // ----------------------------------------------------------------
                                // The 'drivers' static route must be registered BEFORE fleetbaseRoutes
                                // to avoid being swallowed by the /{id} find route.
                                $router->get('gateways/drivers', 'GatewayController@drivers');
                                $router->get('gateways/summary', 'GatewayController@summary');
                                $router->post('gateways/test-credentials', 'GatewayController@testDraftCredentials');

                                $router->fleetbaseRoutes(
                                    'gateways',
                                    function ($router, $controller) {
                                        $router->post('{id}/charge', $controller('charge'));
                                        $router->post('{id}/refund', $controller('refund'));
                                        $router->post('{id}/setup-intent', $controller('setupIntent'));
                                        $router->post('{id}/test-credentials', $controller('testCredentials'));
                                        $router->post('{id}/create-test-order', $controller('createTestOrder'));
                                        $router->post('{id}/register-webhook', $controller('registerWebhook'));
                                        $router->get('{id}/diagnostics', $controller('diagnostics'));
                                        $router->get('{id}/transactions', $controller('transactions'));
                                    }
                                );

                                // ----------------------------------------------------------------
                                // Settings (Invoice / Payment / Accounting)
                                // ----------------------------------------------------------------
                                $router->prefix('settings')->group(function ($router) {
                                    // Invoice settings
                                    $router->get('invoice-settings', 'SettingController@getInvoiceSettings');
                                    $router->post('invoice-settings', 'SettingController@saveInvoiceSettings');

                                    // Payment settings
                                    $router->get('payment-settings', 'SettingController@getPaymentSettings');
                                    $router->post('payment-settings', 'SettingController@savePaymentSettings');

                                    // Accounting settings
                                    $router->get('accounting-settings', 'SettingController@getAccountingSettings');
                                    $router->post('accounting-settings', 'SettingController@saveAccountingSettings');

                                    // Driver cash: the most a driver may hold, and what happens when they go over
                                    $router->get('driver-cash-settings', 'DriverCashController@getSettings');
                                    $router->post('driver-cash-settings', 'DriverCashController@saveSettings');
                                });

                                // ----------------------------------------------------------------
                                // Accounting sync (connections to Xero, QuickBooks Online, ...)
                                // Reading needs `ledger view accounting-sync`, changing `ledger manage
                                // accounting-sync`; the controllers check, the guard cannot map these.
                                // ----------------------------------------------------------------
                                $router->prefix('accounting')->group(function ($router) {
                                    // Providers, and an instance's own app credentials for one (admin only)
                                    $router->get('providers', 'AccountingSyncController@providers');
                                    $router->get('providers/{provider}/app-credentials', 'AccountingSyncController@appCredentials');
                                    $router->put('providers/{provider}/app-credentials', 'AccountingSyncController@saveAppCredentials');

                                    // The company's connection to a provider
                                    $router->post('connections/{provider}/connect', 'AccountingSyncController@connect');
                                    $router->post('connections/{id}/select-tenant', 'AccountingSyncController@selectTenant');
                                    $router->post('connections/{id}/disconnect', 'AccountingSyncController@disconnect');
                                    $router->post('connections/{id}/pause', 'AccountingSyncController@pause');
                                    $router->post('connections/{id}/resume', 'AccountingSyncController@resume');
                                    $router->get('connections/{id}/settings', 'AccountingSyncController@settings');
                                    $router->put('connections/{id}/settings', 'AccountingSyncController@saveSettings');

                                    // Mapping, and the provider's lists the dropdowns use
                                    $router->get('connections/{id}/mappings', 'AccountingSyncMappingController@mappings');
                                    $router->put('connections/{id}/mappings', 'AccountingSyncMappingController@saveMappings');
                                    $router->get('connections/{id}/reference', 'AccountingSyncMappingController@reference');
                                    $router->post('connections/{id}/reference/refresh', 'AccountingSyncMappingController@refreshReference');

                                    // The log, retries and backfill
                                    $router->get('connections/{id}/jobs', 'AccountingSyncJobController@jobs');
                                    $router->post('connections/{id}/retry-failed', 'AccountingSyncJobController@retryFailed');
                                    $router->get('connections/{id}/backfill', 'AccountingSyncJobController@backfillCount');
                                    $router->post('connections/{id}/backfill', 'AccountingSyncJobController@backfill');
                                    $router->get('jobs/{id}', 'AccountingSyncJobController@job');
                                    $router->post('jobs/{id}/retry', 'AccountingSyncJobController@retry');

                                    // One record: sync it now, its status, settling a conflict
                                    $router->post('sync', 'AccountingSyncJobController@sync');
                                    $router->get('links', 'AccountingSyncJobController@links');
                                    $router->post('links/{id}/resolve', 'AccountingSyncJobController@resolveLink');
                                });

                                // ----------------------------------------------------------------
                                // Driver cash (cash on delivery drivers hold, hand-ins at the depot)
                                // ----------------------------------------------------------------
                                $router->get('driver-cash', 'DriverCashController@summary');

                                // ----------------------------------------------------------------
                                // Search
                                // ----------------------------------------------------------------
                                $router->get('search', 'SearchController@search');

                                // ----------------------------------------------------------------
                                // Payment methods a payment recorded by hand can use (extensions add theirs)
                                // ----------------------------------------------------------------
                                $router->get('payment-methods', 'SettingController@paymentMethods');

                                // ----------------------------------------------------------------
                                // Reports & Financial Statements
                                // ----------------------------------------------------------------
                                $router->get('reports/general-ledger', 'ReportController@generalLedger');
                                $router->get('reports/dashboard', 'ReportController@dashboard');
                                $router->get('reports/dashboard/summary', 'ReportController@dashboardSummary');
                                $router->get('reports/dashboard/revenue-trend', 'ReportController@dashboardRevenueTrend');
                                $router->get('reports/dashboard/cash-flow-summary', 'ReportController@dashboardCashFlowSummary');
                                $router->get('reports/dashboard/invoice-status', 'ReportController@dashboardInvoiceStatus');
                                $router->get('reports/dashboard/ar-aging-summary', 'ReportController@dashboardArAgingSummary');
                                $router->get('reports/dashboard/wallet-balances', 'ReportController@dashboardWalletBalances');
                                $router->get('reports/dashboard/activity', 'ReportController@dashboardActivity');
                                $router->get('reports/trial-balance', 'ReportController@trialBalance');
                                $router->get('reports/balance-sheet', 'ReportController@balanceSheet');
                                $router->get('reports/income-statement', 'ReportController@incomeStatement');
                                $router->get('reports/cash-flow', 'ReportController@cashFlow');
                                $router->get('reports/ar-aging', 'ReportController@arAging');
                                $router->get('reports/wallet-summary', 'ReportController@walletSummary');
                            }
                        );
                    }
                );
            }
        );
    }
);
