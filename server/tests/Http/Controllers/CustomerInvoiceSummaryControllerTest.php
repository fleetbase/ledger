<?php

use Fleetbase\Ledger\Auth\Schemas\Ledger;
use Fleetbase\Ledger\Http\Controllers\Internal\v1\CustomerInvoiceSummaryController;
use Fleetbase\Ledger\Http\Filter\InvoiceFilter;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Support\ActionMapper;
use Fleetbase\Support\Auth;
use Fleetbase\TestSupport\RouteRegistrar;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Facade;

require_once __DIR__ . '/InvoiceControllerSupport.php';

/** A request to the summary, carrying its controller the way core's `getController` macro does. */
class CustomerInvoiceSummaryRequest extends Request
{
    public function getController(): CustomerInvoiceSummaryController
    {
        return $this->route()->controller;
    }
}

/** Core's action names, read from Ledger's own permissions: finding every extension's needs an installed app. */
class CustomerInvoiceSummaryActionMapper extends ActionMapper
{
    public static function getActionViaSchemaResource(string $resource, string $method): ?string
    {
        $actions = collect((new Ledger())->resources)->firstWhere('name', $resource)['actions'] ?? [];

        return in_array($method, $actions) ? $method : null;
    }
}

beforeEach(function () {
    bootInvoiceControllerDatabase();
});

function customerInvoiceSummary(string $customer = 'customer-1'): array
{
    return (new CustomerInvoiceSummaryController())->show($customer)->getData(true);
}

test('a customer without invoices has nothing to show', function () {
    expect(customerInvoiceSummary())->toBe(['total' => 0, 'unpaid' => 0, 'next' => []]);
});

test('every invoice counts, those sent and not settled are unpaid, and the three due first lead', function () {
    foreach (['draft', 'paid', 'void', 'cancelled'] as $status) {
        invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'status' => $status, 'due_date' => '2026-01-02', 'balance' => 100]);
    }
    invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'number' => 'NO-DATE', 'status' => 'sent', 'due_date' => null, 'balance' => 400]);
    invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'number' => 'LAST', 'status' => 'viewed', 'due_date' => '2026-03-01', 'balance' => 300]);
    $first = invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'number' => 'FIRST', 'status' => 'overdue', 'due_date' => '2026-01-15', 'balance' => 2401, 'currency' => 'SGD']);
    invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'number' => 'SECOND', 'status' => 'partial', 'due_date' => '2026-02-01', 'balance' => 50]);

    $summary = customerInvoiceSummary();

    expect($summary['total'])->toBe(8)
        ->and($summary['unpaid'])->toBe(4)
        ->and(array_column($summary['next'], 'number'))->toBe(['FIRST', 'SECOND', 'LAST'])
        ->and($summary['next'][0])->toBe([
            'id'       => $first->uuid,
            'number'   => 'FIRST',
            'status'   => 'overdue',
            'currency' => 'SGD',
            'balance'  => 2401,
            'due_date' => '2026-01-15',
        ]);
});

test('an unpaid invoice without a due date says so', function () {
    invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'status' => 'sent', 'due_date' => null]);

    expect(customerInvoiceSummary()['next'][0]['due_date'])->toBeNull();
});

test('only the signed-in organization\'s invoices of that customer count, and deleted ones do not', function () {
    $invoice = invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'number' => 'OURS', 'status' => 'sent']);
    invoiceControllerInvoice(['customer_uuid' => 'customer-2', 'status' => 'sent']);
    invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'number' => 'THEIRS', 'company_uuid' => 'another-company', 'status' => 'sent']);
    invoiceControllerInvoice(['customer_uuid' => 'customer-1', 'status' => 'sent', 'deleted_at' => '2026-01-03 00:00:00']);

    $summary = customerInvoiceSummary();
    expect($summary['total'])->toBe(1)
        ->and($summary['unpaid'])->toBe(1)
        ->and(array_column($summary['next'], 'id'))->toBe([$invoice->uuid]);

    session(['company' => 'another-company']);
    expect(array_column(customerInvoiceSummary()['next'], 'number'))->toBe(['THEIRS']);

    session(['company' => null]);
    expect(customerInvoiceSummary()['total'])->toBe(0);
});

test('the summary is behind sign-in and needs the permission to view invoices', function () {
    RouteRegistrar::reset();
    Facade::clearResolvedInstance('router');
    Container::getInstance()->instance('router', new RouteRegistrar());
    require __DIR__ . '/../../../src/routes.php';
    $routes = array_values(array_filter(RouteRegistrar::$routes, fn (array $route) => $route[2] === 'CustomerInvoiceSummaryController@show'));
    expect($routes)->toHaveCount(1)->and($routes[0][3])->toBe(['fleetbase.protected']);

    $guard = config('auth.defaults.guard');
    config()->set('auth.defaults.guard', 'sanctum');

    // What core's AuthorizationGuard, part of `fleetbase.protected`, asks of a user who is no administrator.
    Capsule::schema('mysql')->create('permissions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->string('guard_name')->nullable();
        $table->timestamps();
    });
    foreach (['ledger view invoice', 'ledger * invoice', 'ledger *', 'ledger list invoice', 'ledger view journal'] as $index => $name) {
        Capsule::table('permissions', null, 'mysql')->insert(['id' => 'permission-' . $index, 'name' => $name, 'guard_name' => 'sanctum']);
    }
    if (class_exists(Fleetbase\Support\PermissionIndex::class)) {
        Fleetbase\Support\PermissionIndex::flush();
    }

    Container::getInstance()->bind(ActionMapper::class, CustomerInvoiceSummaryActionMapper::class);
    $route             = new Route('GET', $routes[0][1], ['controller' => CustomerInvoiceSummaryController::class . '@show']);
    $route->controller = new CustomerInvoiceSummaryController();
    $request           = CustomerInvoiceSummaryRequest::create('/invoices/customer/customer-1/summary', 'GET');
    $request->setRouteResolver(fn () => $route);

    $required = Auth::resolvePermissionsFromRequest($request)->pluck('name')->sort()->values()->all();
    Container::getInstance()->offsetUnset(ActionMapper::class);
    config()->set('auth.defaults.guard', $guard);

    expect($required)->toBe(['ledger *', 'ledger * invoice', 'ledger view invoice']);
});

test('the invoice list takes one status or several', function () {
    $statuses = function (string $value): array {
        $filter  = new InvoiceFilter(new Request());
        $builder = new ReflectionProperty(Fleetbase\Http\Filter\Filter::class, 'builder');
        $builder->setValue($filter, Invoice::query());
        $filter->status($value);

        return $builder->getValue($filter)->pluck('status')->sort()->values()->all();
    };
    foreach (['draft', 'overdue', 'paid', 'sent'] as $status) {
        invoiceControllerInvoice(['status' => $status]);
    }

    expect($statuses('paid'))->toBe(['paid'])
        ->and($statuses('sent, overdue'))->toBe(['overdue', 'sent']);
});
