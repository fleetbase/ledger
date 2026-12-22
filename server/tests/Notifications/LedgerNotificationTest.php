<?php

use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Notifications\DriverCashLimitReached;
use Fleetbase\Ledger\Notifications\InvoiceSent;
use Fleetbase\Ledger\Notifications\RefundUriAvailable;
use Fleetbase\Models\Company;
use Fleetbase\Support\Utils;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Collection;

final class InvoiceSentProbe extends InvoiceSent
{
    public function useCompany(?Company $company): void
    {
        $this->company = $company;
    }

    public function lookupCompany(): ?Company
    {
        return $this->company();
    }
}

final class RefundUriAvailableProbe extends RefundUriAvailable
{
    public function useCompany(?Company $company): void
    {
        $this->company = $company;
    }

    public function lookupCompany(): ?Company
    {
        return $this->company();
    }
}

final class NotificationInvoiceProbe extends Invoice
{
    public function loadMissing($relations)
    {
        return $this;
    }
}

function notificationInvoice(array $attributes = [], mixed $customer = null, mixed $order = null, array $items = []): Invoice
{
    $invoice = new NotificationInvoiceProbe();
    $invoice->setRawAttributes(array_merge([
        'public_id'    => 'invoice_public_1',
        'company_uuid' => 'company-1',
        'number'       => 'INV-1001',
        'currency'     => 'usd',
        'date'         => '2026-07-01',
        'due_date'     => '2026-07-31',
        'subtotal'     => 1250,
        'tax'          => 125,
        'total_amount' => 1375,
        'amount_paid'  => 375,
        'balance'      => 1000,
    ], $attributes), true);
    $invoice->setRelation('customer', $customer);
    $invoice->setRelation('order', $order);
    $invoice->setRelation('items', new Collection($items));

    return $invoice;
}

beforeEach(function () {
    $capsule = new Capsule(Container::getInstance());
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'testing');
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('testing');
    Container::getInstance()->instance('db', $capsule->getDatabaseManager());

    Capsule::schema('mysql')->create('companies', function ($table) {
        $table->string('uuid')->primary();
        $table->string('name');
        $table->timestamps();
        $table->softDeletes();
    });
    Capsule::connection('mysql')->table('companies')->insert([
        'uuid'       => 'company-1',
        'name'       => 'Database Merchant',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

test('invoice sent mail renders the complete customer invoice and line item contract', function () {
    $company = new Company();
    $company->setRawAttributes(['name' => 'Acme Logistics', 'logo_url' => 'https://img.test/logo.png'], true);
    $customer = (object) ['name' => 'Ada Customer', 'email' => 'ada@example.test'];
    $order    = (object) ['tracking_number' => 'TRK-101'];
    $invoice  = notificationInvoice([], $customer, $order, [
        (object) ['description' => str_repeat('Long service ', 20), 'quantity' => 2, 'unit_price' => 500, 'amount' => 1000],
        (object) ['description' => null, 'quantity' => 0.5, 'unit_price' => null, 'amount' => 250],
    ]);
    $notification = new InvoiceSentProbe($invoice);
    $notification->useCompany($company);

    $mail = $notification->toMail((object) []);

    expect($notification->via((object) []))->toBe(['mail'])
        ->and($mail->subject)->toBe('Invoice INV-1001 from Acme Logistics')
        ->and($mail->view)->toBe('ledger::mail.invoice-sent')
        ->and($mail->viewData['companyLogoUrl'])->toContain('image-file-icon.png')
        ->and($mail->viewData['customerName'])->toBe('Ada Customer')
        ->and($mail->viewData['customerEmail'])->toBe('ada@example.test')
        ->and($mail->viewData['invoiceDate'])->toBe('Jul 1, 2026')
        ->and($mail->viewData['dueDate'])->toBe('Jul 31, 2026')
        ->and($mail->viewData['orderLabel'])->toBe('TRK-101')
        ->and($mail->viewData['subtotal'])->toBe('USD 12.50')
        ->and($mail->viewData['total'])->toBe('USD 13.75')
        ->and($mail->viewData['hasAmountPaid'])->toBeTrue()
        ->and($mail->viewData['items'][0]['quantity'])->toBe('2')
        ->and(strlen($mail->viewData['items'][0]['description']))->toBeLessThanOrEqual(143)
        ->and($mail->viewData['items'][1]['description'])->toBe('Invoice item')
        ->and($mail->viewData['items'][1]['quantity'])->toBe('0.5')
        ->and($mail->viewData['items'][1]['unitPrice'])->toBe('USD 5.00')
        ->and($mail->viewData['invoiceUrl'])->toContain('invoice_public_1');
});

test('invoice sent mail provides safe fallbacks for sparse invoice relationships', function () {
    $tracking = (object) ['tracking_number' => 'TRK-NESTED'];
    $order    = (object) ['tracking_number' => null, 'trackingNumber' => $tracking, 'public_id' => 'order-1', 'uuid' => 'order-uuid'];
    $customer = (object) ['display_name' => 'Fallback Customer', 'contact_email' => 'contact@example.test'];
    $invoice  = notificationInvoice([
        'number'      => null,
        'currency'    => null,
        'date'        => null,
        'due_date'    => null,
        'amount_paid' => 0,
    ], $customer, $order);
    $notification = new InvoiceSentProbe($invoice);
    $notification->useCompany(new Company());

    $mail = $notification->toMail((object) []);

    expect($mail->subject)->toBe('Invoice invoice_public_1 from Your service provider')
        ->and($mail->viewData['customerName'])->toBe('Fallback Customer')
        ->and($mail->viewData['customerEmail'])->toBe('contact@example.test')
        ->and($mail->viewData['orderLabel'])->toBe('TRK-NESTED')
        ->and($mail->viewData['items'])->toBe([])
        ->and($mail->viewData['invoiceDate'])->toBeNull()
        ->and($mail->viewData['dueDate'])->toBeNull()
        ->and($mail->viewData['hasAmountPaid'])->toBeFalse()
        ->and($mail->viewData['balance'])->toBe('USD 10.00');

    $invoice->setRelation('order', null);
    $mailWithoutOrder = $notification->toMail((object) []);
    expect($mailWithoutOrder->viewData['orderLabel'])->toBeNull();
});

test('invoice sent mail says what was written, copies who was asked and marks a reminder', function () {
    $notification = new InvoiceSentProbe(notificationInvoice(), ['cc' => ['boss@example.test'], 'subject' => 'Yours', 'message' => 'Hello']);
    $notification->useCompany(new Company());
    $mail = $notification->toMail((object) []);

    expect($mail->subject)->toBe('Yours')
        ->and($mail->viewData['personal'])->toBe('Hello')
        ->and($mail->cc)->toBe([['boss@example.test', null]]);

    $reminder = new InvoiceSentProbe(notificationInvoice(), ['is_reminder' => true]);
    $reminder->useCompany(new Company());
    expect($reminder->toMail((object) [])->subject)->toBe('Reminder: invoice INV-1001 from Your service provider');
});

test('refund URI mail renders provider handoff and customer context', function () {
    $company = new Company();
    $company->setRawAttributes(['name' => 'Refund Merchant', 'logo_url' => 'logo.svg'], true);
    $customer = (object) ['email' => 'refund@example.test'];
    $order    = (object) ['tracking_number' => null, 'trackingNumber' => null, 'public_id' => 'order-public'];
    $invoice  = notificationInvoice([], $customer, $order);
    $refund   = new GatewayTransaction();
    $refund->setRawAttributes([
        'public_id'  => 'refund-public',
        'uuid'       => 'refund-uuid',
        'amount'     => 425,
        'currency'   => 'eur',
        'created_at' => '2026-07-15 13:45:00',
    ], true);
    $notification = new RefundUriAvailableProbe($invoice, $refund, 'taler://refund/example');
    $notification->useCompany($company);

    $mail = $notification->toMail((object) []);

    expect($notification->via((object) []))->toBe(['mail'])
        ->and($mail->subject)->toBe('Refund available for invoice INV-1001')
        ->and($mail->view)->toBe('ledger::mail.refund-uri-available')
        ->and($mail->viewData['companyName'])->toBe('Refund Merchant')
        ->and($mail->viewData['customerName'])->toBe('refund@example.test')
        ->and($mail->viewData['orderLabel'])->toBe('order-public')
        ->and($mail->viewData['refundAmount'])->toBe('EUR 4.25')
        ->and($mail->viewData['refundUri'])->toBe('taler://refund/example')
        ->and($mail->viewData['refundUrl'])->toContain('refund-public')
        ->and($mail->viewData['invoiceUrl'])->toContain('invoice_public_1')
        ->and($mail->viewData['issuedAt'])->toBe('Jul 15, 2026 13:45');
});

test('refund URI mail falls back across missing company order currency and identifiers', function () {
    $invoice = notificationInvoice(['number' => null, 'currency' => 'mnt'], null, null);
    $refund  = new GatewayTransaction();
    $refund->setRawAttributes([
        'public_id'  => null,
        'uuid'       => 'refund-uuid-only',
        'amount'     => 1000,
        'currency'   => null,
        'created_at' => null,
    ], true);
    $notification = new RefundUriAvailableProbe($invoice, $refund, 'taler://refund/fallback');
    $notification->useCompany(new Company());

    $mail = $notification->toMail((object) []);

    expect($mail->subject)->toBe('Refund available for invoice invoice_public_1')
        ->and($mail->viewData['companyName'])->toBe('Your service provider')
        ->and($mail->viewData['companyLogoUrl'])->toContain('image-file-icon.png')
        ->and($mail->viewData['customerName'])->toBeNull()
        ->and($mail->viewData['orderLabel'])->toBeNull()
        ->and($mail->viewData['refundAmount'])->toBe('MNT 10.00')
        ->and($mail->viewData['refundUrl'])->toContain('refund-uuid-only')
        ->and($mail->viewData['issuedAt'])->toBeNull();
});

test('ledger notifications resolve and cache the invoice company when not preloaded', function () {
    $invoice = notificationInvoice();
    $refund  = new GatewayTransaction();
    $refund->setRawAttributes(['uuid' => 'refund-1'], true);

    $invoiceNotification = new InvoiceSentProbe($invoice);
    $refundNotification  = new RefundUriAvailableProbe($invoice, $refund, 'taler://refund/cache');

    expect($invoiceNotification->lookupCompany()?->name)->toBe('Database Merchant')
        ->and($invoiceNotification->lookupCompany()?->uuid)->toBe('company-1')
        ->and($refundNotification->lookupCompany()?->name)->toBe('Database Merchant')
        ->and($refundNotification->lookupCompany()?->uuid)->toBe('company-1');
});

/** Money formatting reads the ISO currency list from where Laravel's money config points. */
function useMoneyCurrencies(): void
{
    config()->set('money.isoCurrenciesPath', dirname((new ReflectionClass(Money\Currencies\ISOCurrencies::class))->getFileName(), 3) . '/resources/currency.php');
}

test('driver cash limit reached tells dispatch by mail and in the console who is over and what happens next', function () {
    useMoneyCurrencies();
    $driver       = (object) ['uuid' => 'driver-uuid', 'public_id' => 'driver_public', 'name' => 'Bat Erdene'];
    $context      = ['holding' => 650000, 'limit' => 500000, 'currency' => 'MNT', 'stop_cod_offers' => true];
    $notification = new DriverCashLimitReached($driver, $context);

    $mail  = $notification->toMail((object) []);
    $array = $notification->toArray((object) []);

    expect($notification->via((object) []))->toBe(['mail', 'database'])
        ->and(DriverCashLimitReached::$package)->toBe('ledger')
        ->and($mail->subject)->toBe('Bat Erdene is over the cash limit')
        ->and($mail->introLines)->toBe([
            'Bat Erdene holds ' . Utils::moneyFormat(650000, 'MNT') . ', over the ' . Utils::moneyFormat(500000, 'MNT') . ' limit.',
            'New cash-on-delivery orders are not offered to them until they hand in.',
        ])
        ->and($array)->toBe([
            'event'       => 'driver.cash_limit_reached',
            'driver_id'   => 'driver_public',
            'driver_uuid' => 'driver-uuid',
            'context'     => $context,
            'message'     => $mail->introLines[0] . ' ' . $mail->introLines[1],
        ]);
});

test('driver cash limit reached names an unnamed driver by id, or as a driver, in dollars by default', function () {
    useMoneyCurrencies();
    $byId    = new DriverCashLimitReached((object) ['public_id' => 'driver_public'], ['holding' => 1500, 'limit' => 1000]);
    $unknown = new DriverCashLimitReached((object) []);

    expect($byId->toMail((object) [])->subject)->toBe('A driver is over the cash limit')
        ->and($byId->toMail((object) [])->introLines)->toBe([
            'driver_public holds ' . Utils::moneyFormat(1500, 'USD') . ', over the ' . Utils::moneyFormat(1000, 'USD') . ' limit.',
            'Ask them to hand in at the depot.',
        ])
        ->and($unknown->toArray((object) []))->toMatchArray([
            'driver_id'   => null,
            'driver_uuid' => null,
            'context'     => [],
            'message'     => 'A driver holds ' . Utils::moneyFormat(0, 'USD') . ', over the ' . Utils::moneyFormat(0, 'USD') . ' limit. Ask them to hand in at the depot.',
        ])
        ->and(Utils::moneyFormat(1500, 'USD'))->toBe('$15.00');
});

/* Laravel's report() is not in the harness: what was reported is kept for the test to read. */
if (!function_exists('report')) {
    function report($exception): void
    {
        $GLOBALS['ledger_reported'][] = $exception;
    }
}

// The views are Laravel's: a test only has to know which one was asked for, and for which invoice.
if (!function_exists('Fleetbase\Ledger\Support\view')) {
    eval('namespace Fleetbase\Ledger\Support; function view($name, $data = []) { return new class($name . " " . ($data["number"] ?? "")) { public function __construct(private string $html) {} public function render() { return $this->html; } }; }');
}

/** Stands in for the PDF writer, or for one that cannot write a file. */
function notificationPdfWriter(bool $breaks = false): void
{
    $writer = new class($breaks) {
        private string $html = '';

        public function __construct(private bool $breaks)
        {
        }

        public function loadHTML(string $html, ?string $encoding = null): static
        {
            $this->html = $html;

            return $this;
        }

        public function setPaper($paper): static
        {
            return $this;
        }

        public function output(): string
        {
            if ($this->breaks) {
                throw new RuntimeException('No fonts.');
            }

            return "PDF of {$this->html}";
        }
    };
    Container::getInstance()->instance('dompdf.wrapper', $writer);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('dompdf.wrapper');
}

test('a receipt says what arrived, how, and what is left, with the invoice attached', function () {
    notificationPdfWriter();
    $mail = (new Fleetbase\Ledger\Notifications\PaymentReceipt(notificationInvoice(), 375, ['paid_at' => '2026-07-02 09:30:00', 'method' => 'bank_transfer', 'reference' => 'R-1']))->toMail((object) []);

    expect($mail->subject)->toBe('Receipt for invoice INV-1001 from Database Merchant')
        ->and($mail->view)->toBe('ledger::mail.notice')
        ->and($mail->viewData)->toMatchArray(['companyName' => 'Database Merchant', 'kind' => 'Receipt', 'title' => 'USD 3.75 received', 'text' => 'Thank you. Your payment for invoice INV-1001 arrived.'])
        ->and($mail->viewData['facts'])->toBe(['Invoice' => 'INV-1001', 'Received on' => '2 Jul 2026', 'Paid by' => 'Bank transfer', 'Reference' => 'R-1', 'Left to pay' => 'USD 10.00'])
        ->and($mail->viewData['button'][1])->toContain('invoice_public_1')
        ->and($mail->rawAttachments)->toBe([['data' => 'PDF of ledger::pdf.invoice INV-1001', 'name' => 'invoice-INV-1001.pdf', 'options' => ['mime' => 'application/pdf']]]);
});

test('a receipt for the last of an invoice says it is paid, and goes without a file that cannot be made', function () {
    notificationPdfWriter(breaks: true);
    $GLOBALS['ledger_reported'] = [];
    $receipt                    = new Fleetbase\Ledger\Notifications\PaymentReceipt(notificationInvoice(['number' => null, 'currency' => null, 'balance' => 0, 'company_uuid' => 'nobody']), 1000, ['method' => 'manual']);
    $mail                       = $receipt->toMail((object) []);

    expect($receipt->via((object) []))->toBe(['mail'])
        ->and($mail->subject)->toBe('Receipt for invoice invoice_public_1 from Your service provider')
        ->and($mail->viewData['text'])->toBe('Thank you. Your payment for invoice invoice_public_1 arrived, and it is paid in full.')
        ->and($mail->viewData['facts'])->toBe(['Invoice' => 'invoice_public_1', 'Left to pay' => 'USD 0.00'])
        ->and($mail->rawAttachments)->toBe([])
        ->and($GLOBALS['ledger_reported'])->toHaveCount(1);
});

test('a statement lists every open invoice with what is left of each, totalled by currency', function () {
    Illuminate\Support\Carbon::setTestNow('2026-08-15 12:00:00');
    $late      = notificationInvoice(['number' => 'INV-1', 'balance' => 1000, 'due_date' => '2026-08-01']);
    $notDue    = notificationInvoice(['number' => null, 'public_id' => 'invoice_public_2', 'balance' => 500, 'due_date' => null, 'date' => null]);
    $dollars   = notificationInvoice(['number' => 'INV-3', 'currency' => 'sgd', 'balance' => 250]);
    $statement = new Fleetbase\Ledger\Notifications\CustomerStatement(collect([$late, $notDue, $dollars]), 'Please pay soon.');
    $mail      = $statement->toMail((object) []);

    expect($statement->via((object) []))->toBe(['mail'])
        ->and($mail->subject)->toBe('Your statement from Database Merchant')
        ->and($mail->viewData)->toMatchArray(['kind' => 'Statement, 15 Aug 2026', 'title' => 'USD 15.00 and SGD 2.50 to pay', 'text' => 'Please pay soon.', 'columns' => ['Invoice', 'Issued', 'Due', 'Left to pay'], 'button' => null])
        ->and(array_column($mail->viewData['rows'], 'is_late'))->toBe([true, false, true])
        ->and(array_column($mail->viewData['rows'], 'cells'))->toBe([
            ['INV-1', '1 Jul 2026', '1 Aug 2026', 'USD 10.00'],
            ['invoice_public_2', '', '', 'USD 5.00'],
            ['INV-3', '1 Jul 2026', '31 Jul 2026', 'SGD 2.50'],
        ])
        ->and($mail->viewData['rows'][0]['url'])->toContain('invoice_public_1');

    $plain = (new Fleetbase\Ledger\Notifications\CustomerStatement(collect([notificationInvoice(['company_uuid' => 'nobody'])])))->toMail((object) []);
    expect($plain->subject)->toBe('Your statement from Your service provider')
        ->and($plain->viewData['text'])->toBe('These invoices are still open. If you have paid already, please ignore this.');
    Illuminate\Support\Carbon::setTestNow();
});

test('an invoice email carries its PDF when asked, and goes without one that cannot be made', function () {
    notificationPdfWriter();
    $mail = (new InvoiceSentProbe(notificationInvoice(), ['attach_pdf' => true]))->toMail((object) []);
    expect($mail->rawAttachments)->toBe([['data' => 'PDF of ledger::pdf.invoice INV-1001', 'name' => 'invoice-INV-1001.pdf', 'options' => ['mime' => 'application/pdf']]]);

    notificationPdfWriter(breaks: true);
    $GLOBALS['ledger_reported'] = [];
    $mail                       = (new InvoiceSentProbe(notificationInvoice(), ['attach_pdf' => true]))->toMail((object) []);
    expect($mail->rawAttachments)->toBe([])->and($GLOBALS['ledger_reported'])->toHaveCount(1);
});
