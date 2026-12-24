<?php

use Carbon\Carbon;
use Fleetbase\Ledger\Console\Commands\SendInvoiceReminders;
use Fleetbase\Ledger\Models\InvoiceActivity;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/../../Http/Controllers/InvoiceControllerSupport.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 09:00:00');
    bootInvoiceControllerDatabase();
    Capsule::schema()->table('ledger_invoices', fn ($table) => $table->boolean('remind')->nullable());
    invoiceControllerActivityTable();
});

afterEach(fn () => Carbon::setTestNow());

test('only invoices that ask for reminders get one, on their days, once a day', function () {
    $due = fn (string $date, array $more = []) => invoiceControllerInvoice(array_merge(['status' => 'sent', 'sent_at' => now()->subDays(20), 'due_date' => $date, 'balance' => 500, 'remind' => true], $more));

    $soon  = $due('2026-12-24');
    $today = $due('2026-12-21');
    $late  = $due('2026-12-14');
    $due('2026-12-22');
    $due('2026-12-21', ['remind' => false]);
    $due('2026-12-21', ['remind' => null]);
    $due('2026-12-21', ['status' => 'draft', 'sent_at' => null]);
    $due('2026-12-21', ['status' => 'paid', 'balance' => 0]);
    InvoiceActivity::note($due('2026-12-21'), InvoiceActivity::SENT, ['to' => 'a@example.test']);

    $service = new InvoiceControllerServiceSpy();
    Container::getInstance()->instance(Fleetbase\Ledger\Services\InvoiceService::class, $service);
    $command = new SendInvoiceReminders();
    $command->setLaravel(Container::getInstance());
    $tester = new CommandTester($command);

    expect($tester->execute([]))->toBe(0)
        ->and(array_column($service->calls, 1))->toBe([$soon->uuid, $today->uuid, $late->uuid])
        ->and($tester->getDisplay())->toContain('Sent 3');
});

test('a reminder that cannot go is logged, and the others still go', function () {
    $due     = fn (array $more = []) => invoiceControllerInvoice(array_merge(['status' => 'sent', 'sent_at' => now()->subDays(20), 'due_date' => '2026-12-21', 'balance' => 500, 'remind' => true], $more));
    $failing = $due();
    $fine    = $due();

    $log = new class {
        public array $warnings = [];

        public function channel(string $name): static
        {
            return $this;
        }

        public function warning(string $message, array $context = []): void
        {
            $this->warnings[] = [$message, $context];
        }
    };
    Container::getInstance()->instance('log', $log);
    Illuminate\Support\Facades\Facade::clearResolvedInstance('log');

    $service = new class($failing->uuid) extends InvoiceControllerServiceSpy {
        public function __construct(private string $refuses)
        {
        }

        public function send(Fleetbase\Ledger\Models\Invoice $invoice, array $email = []): Fleetbase\Ledger\Models\Invoice
        {
            if ($invoice->uuid === $this->refuses) {
                throw new InvalidArgumentException('Customer email is missing.');
            }

            return parent::send($invoice, $email);
        }
    };
    Container::getInstance()->instance(Fleetbase\Ledger\Services\InvoiceService::class, $service);
    $command = new SendInvoiceReminders();
    $command->setLaravel(Container::getInstance());
    $tester = new CommandTester($command);

    expect($tester->execute([]))->toBe(0)
        ->and(array_column($service->calls, 1))->toBe([$fine->uuid])
        ->and($log->warnings)->toBe([['[Ledger] Invoice reminder was not sent.', ['invoice' => $failing->uuid, 'error' => 'Customer email is missing.']]])
        ->and($tester->getDisplay())->toContain('Sent 1');
});
