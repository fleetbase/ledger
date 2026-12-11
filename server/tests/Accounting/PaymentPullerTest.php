<?php

use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\DTO\PulledPayment;
use Fleetbase\Ledger\Accounting\Services\PaymentPuller;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Models\Transaction;
use Fleetbase\Ledger\Services\InvoiceService;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Fleetbase\TestSupport\EventRecorder;
use Illuminate\Support\Carbon;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

/** A connection and an invoice of 1,000 that is in the provider as `inv-1`. */
function accountingPullSetup(array $invoice = [], array $connection = []): array
{
    $connection = World::connection($connection);
    $invoice    = World::invoice($invoice);
    World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['external_id' => 'inv-1']);

    return [$connection, $invoice];
}

test('a payment recorded there is recorded here once, marked as theirs so it is never sent back', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    [$connection, $invoice]    = accountingPullSetup();
    $paidAt                    = Carbon::parse('2026-06-14 09:30:00');
    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 400, 'usd', $paidAt, 'BACS 4471', 'active', Carbon::parse('2026-06-14 09:31:00'), ['account' => 'acc-090'])];

    $summary = World::puller()->pull($connection);

    $payment = Transaction::query()->where('subject_uuid', $invoice->uuid)->first();
    $link    = AccountingLink::query()->where('local_type', AccountingLink::TYPE_PAYMENT)->first();
    $event   = collect(EventRecorder::$events)->first(fn ($event) => $event instanceof InvoicePaymentRecorded);

    expect($summary)->toBe(['recorded' => 1, 'skipped' => 0, 'flagged' => 0])
        ->and($payment->only(['amount', 'payment_method', 'reference', 'type', 'currency']))->toBe(['amount' => 400, 'payment_method' => 'fakebooks', 'reference' => 'pay-1', 'type' => 'invoice_payment', 'currency' => 'USD'])
        ->and($payment->settled_at->equalTo($paidAt))->toBeTrue()
        ->and($payment->meta)->toBe(['accounting_provider' => 'fakebooks', 'accounting_external_id' => 'pay-1', 'accounting_reference' => 'BACS 4471', 'accounting_amount' => 400, 'origin' => 'fakebooks'])
        ->and($invoice->refresh()->only(['amount_paid', 'balance', 'status']))->toBe(['amount_paid' => 400, 'balance' => 600, 'status' => 'partial'])
        ->and($link->only(['company_uuid', 'connection_uuid', 'local_uuid', 'external_type', 'external_id', 'origin', 'state', 'data']))->toBe([
            'company_uuid' => World::COMPANY, 'connection_uuid' => $connection->uuid, 'local_uuid' => $payment->uuid, 'external_type' => 'Payment', 'external_id' => 'pay-1',
            'origin'       => AccountingLink::ORIGIN_PROVIDER, 'state' => AccountingLink::STATE_SYNCED, 'data' => ['account' => 'acc-090'],
        ])
        ->and($link->external_updated_at->toDateTimeString())->toBe('2026-06-14 09:31:00')
        ->and($event->origin)->toBe('fakebooks')
        ->and($event->transaction->uuid)->toBe($payment->uuid)
        ->and($connection->refresh()->last_pulled_at->toDateTimeString())->toBe('2026-06-15 12:00:00')
        ->and(AccountingSyncLog::query()->count())->toBe(0);

    // Reported again by the next pull (they overlap): nothing more is recorded.
    Carbon::setTestNow('2026-06-15 12:15:00');
    expect(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 1, 'flagged' => 0])
        ->and(Transaction::query()->count())->toBe(1)
        ->and($invoice->refresh()->amount_paid)->toBe(400);
});

test('each pull reaches back a little before the last one', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    $since = fn () => collect(World::$provider->callsTo('pullPayments'))->last()['arguments'][1]?->toDateTimeString();

    $never = World::connection(['connected_at' => '2026-06-10 08:00:00']);
    World::puller()->pull($never);
    expect($since())->toBe('2026-06-10 07:55:00');

    Carbon::setTestNow('2026-06-15 12:15:00');
    World::puller()->pull($never);
    expect($since())->toBe('2026-06-15 11:55:00')
        ->and($never->last_pulled_at->toDateTimeString())->toBe('2026-06-15 12:15:00');

    // Nothing to go on at all: everything is asked for.
    World::puller()->pull(World::connection(['company_uuid' => 'company-2', 'connected_at' => null]));
    expect($since())->toBeNull();
});

test('a connection that does not pull is passed over without a word', function (array $settings, array $capabilities, ?string $provider) {
    $connection = World::connection(array_filter(['settings' => $settings, 'provider' => $provider]));
    foreach ($capabilities as $capability => $value) {
        World::$provider->capabilities[$capability] = $value;
    }
    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 400)];

    expect(World::puller()->wanted($connection))->toBeFalse()
        ->and(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 0, 'flagged' => 0])
        ->and(World::$provider->calls)->toBe([])
        ->and(AccountingSyncLog::query()->count())->toBe(0)
        ->and(World::logged())->toBe([])
        ->and($connection->refresh()->last_pulled_at)->toBeNull();
})->with([
    'turned off by the user'       => [['pull_payments' => false], [], null],
    'provider cannot report them'  => [[], [Capability::PULL_PAYMENTS => false], null],
    'provider is not installed'    => [[], [], 'otherbooks'],
]);

test('a connection that pulls is wanted, and a pull needs tokens', function () {
    expect(World::puller()->wanted(World::connection()))->toBeTrue()
        ->and(fn () => World::puller()->pull(World::connection(['company_uuid' => 'company-2'], null, false)))->toThrow(AccountingSyncException::class, 'This connection has no tokens. Connect it again.');
});

test('payments that are not for Ledger, or already known, are skipped', function () {
    [$connection, $invoice] = accountingPullSetup();
    // One Ledger sent there itself.
    $sent = World::payment($invoice);
    World::link($connection, AccountingLink::TYPE_PAYMENT, $sent->uuid, ['external_id' => 'pay-sent']);
    // A link to an invoice that has since been deleted here.
    World::link($connection, AccountingLink::TYPE_INVOICE, 'deleted-invoice', ['external_id' => 'inv-gone']);

    World::$provider->payments = [
        new PulledPayment('pay-sent', 'inv-1', 400, 'USD'),
        new PulledPayment('pay-other', 'inv-not-ours', 250, 'USD'),
        new PulledPayment('pay-gone', 'inv-gone', 250, 'USD'),
        new PulledPayment('pay-deleted-unknown', 'inv-1', 250, 'USD', null, null, 'deleted'),
    ];

    expect(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 4, 'flagged' => 0])
        ->and(Transaction::query()->count())->toBe(1)
        ->and(AccountingSyncLog::query()->count())->toBe(0)
        ->and(World::logged('debug'))->toHaveCount(2)
        ->and($connection->refresh()->last_pulled_at)->not->toBeNull();
});

test('a payment deleted there is flagged for a person and Ledger is left as it is', function () {
    [$connection, $invoice]    = accountingPullSetup(['amount_paid' => 400, 'balance' => 600, 'status' => 'partial']);
    $payment                   = World::payment($invoice, ['payment_method' => 'fakebooks', 'reference' => 'pay-1']);
    $link                      = World::link($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid, ['external_id' => 'pay-1', 'origin' => AccountingLink::ORIGIN_PROVIDER]);
    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 400, 'USD', null, null, 'deleted')];

    expect(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 0, 'flagged' => 1])
        ->and($link->refresh()->only(['state', 'state_reason']))->toBe(['state' => AccountingLink::STATE_DELETED_THERE, 'state_reason' => 'Deleted in Fakebooks.'])
        ->and($invoice->refresh()->amount_paid)->toBe(400)
        ->and(Transaction::query()->count())->toBe(1)
        ->and(AccountingSyncLog::query()->pluck('summary')->all())->toBe(['A payment (pay-1) was deleted in Fakebooks. Ledger still has it: remove or refund it here if it should go.']);

    // Reported again: already flagged.
    expect(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 1, 'flagged' => 0])
        ->and(AccountingSyncLog::query()->count())->toBe(1);
});

test('a payment that cannot be applied is noted once a day and not recorded', function (array $invoice, PulledPayment $payment, string $note) {
    [$connection, $invoice]    = accountingPullSetup($invoice);
    World::$provider->payments = [$payment];

    expect(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 0, 'flagged' => 1])
        ->and(World::puller()->pull($connection))->toBe(['recorded' => 0, 'skipped' => 0, 'flagged' => 1])
        ->and(Transaction::query()->count())->toBe(0)
        ->and(AccountingLink::query()->where('local_type', AccountingLink::TYPE_PAYMENT)->count())->toBe(0)
        ->and(AccountingSyncLog::query()->get()->map(fn ($log) => [$log->level, $log->summary])->all())->toBe([['warning', str_replace('{number}', $invoice->number, $note)]]);
})->with([
    'another currency'     => [[], new PulledPayment('pay-1', 'inv-1', 400, 'EUR'), "A payment in Fakebooks (pay-1) on invoice {number} is in EUR, not the invoice's USD. It was not recorded in Ledger."],
    'nothing left to pay'  => [['amount_paid' => 1000, 'balance' => 0, 'status' => 'paid'], new PulledPayment('pay-1', 'inv-1', 400, 'USD'), 'A payment in Fakebooks (pay-1) on invoice {number} was not recorded in Ledger: the invoice has nothing left to pay here.'],
    'the invoice is void'  => [['status' => 'void'], new PulledPayment('pay-1', 'inv-1', 400), 'A payment in Fakebooks (pay-1) on invoice {number} was not recorded in Ledger: the invoice has nothing left to pay here.'],
    'a payment of nothing' => [[], new PulledPayment('pay-1', 'inv-1', 0, 'USD'), 'A payment in Fakebooks (pay-1) on invoice {number} was not recorded in Ledger: the invoice has nothing left to pay here.'],
]);

test('a payment for more than is owed here records what is owed and says so', function () {
    [$connection, $invoice]    = accountingPullSetup(['amount_paid' => 700, 'balance' => 300, 'status' => 'partial']);
    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 1000)];

    expect(World::puller()->pull($connection))->toBe(['recorded' => 1, 'skipped' => 0, 'flagged' => 0]);

    $payment = Transaction::query()->first();
    expect($payment->amount)->toBe(300)
        ->and($payment->meta['accounting_amount'])->toBe(1000)
        ->and($payment->meta)->not->toHaveKey('accounting_reference')
        ->and($invoice->refresh()->only(['amount_paid', 'balance', 'status']))->toBe(['amount_paid' => 1000, 'balance' => 0, 'status' => 'paid'])
        ->and(AccountingSyncLog::query()->pluck('summary')->all())->toBe(["A payment in Fakebooks (pay-1) was for more than invoice {$invoice->number} still owed in Ledger. Only what was owed was recorded."]);
});

test('one payment that cannot be recorded does not stop the rest, and the next pull tries it again', function () {
    Carbon::setTestNow('2026-06-15 12:00:00');
    [$connection, $invoice] = accountingPullSetup([], ['last_pulled_at' => '2026-06-15 11:45:00']);
    $second                 = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $second->uuid, ['external_id' => 'inv-2']);

    $invoices = new class(World::$ledger) extends InvoiceService {
        public ?string $refuse = null;

        public function recordPayment(Invoice $invoice, int $amount, array $options = []): Invoice
        {
            if ($invoice->uuid === $this->refuse) {
                throw new RuntimeException('The period is closed.');
            }

            return parent::recordPayment($invoice, $amount, $options);
        }
    };
    $invoices->refuse          = $invoice->uuid;
    $puller                    = new PaymentPuller(World::$registry, World::connections(), $invoices);
    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 400), new PulledPayment('pay-2', 'inv-2', 250)];

    expect($puller->pull($connection))->toBe(['recorded' => 1, 'skipped' => 0, 'flagged' => 1])
        ->and(Transaction::query()->pluck('reference')->all())->toBe(['pay-2'])
        ->and(AccountingLink::query()->where('local_type', AccountingLink::TYPE_PAYMENT)->pluck('external_id')->all())->toBe(['pay-2'])
        ->and(AccountingSyncLog::query()->pluck('summary')->all())->toBe(['A payment recorded in Fakebooks (pay-1) could not be recorded in Ledger: The period is closed.'])
        ->and(World::logged('warning'))->toBe(['[Accounting sync] A payment from the provider could not be recorded.'])
        // The pull was not complete, so the next one starts from the same place.
        ->and($connection->refresh()->last_pulled_at->toDateTimeString())->toBe('2026-06-15 11:45:00');

    // The same trouble a quarter of an hour later is not logged for the user again.
    Carbon::setTestNow('2026-06-15 12:15:00');
    $puller->pull($connection);
    expect(AccountingSyncLog::query()->count())->toBe(1);

    $invoices->refuse = null;
    expect($puller->pull($connection))->toBe(['recorded' => 1, 'skipped' => 1, 'flagged' => 0])
        ->and($connection->refresh()->last_pulled_at->toDateTimeString())->toBe('2026-06-15 12:15:00');
});

test('a pulled payment is not queued to go back where it came from', function () {
    [$connection, $invoice]    = accountingPullSetup();
    World::$provider->payments = [new PulledPayment('pay-1', 'inv-1', 400)];
    World::puller()->pull($connection);
    $payment = Transaction::query()->first();

    // Even asked for by hand, the processor refuses to send it back.
    $job = World::processor()->process(World::queue()->syncNow($connection, AccountingLink::TYPE_PAYMENT, $payment->uuid, 'user-1'));

    expect($job->state)->toBe('skipped')
        ->and($job->error_message)->toBe('The payment was recorded in Fakebooks, so it is not sent back.')
        ->and(World::$provider->callsTo('pushPayment'))->toBe([]);
});
