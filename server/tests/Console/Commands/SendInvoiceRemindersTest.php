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
