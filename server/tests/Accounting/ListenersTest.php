<?php

use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\Listeners\NoteRefundOnSyncedInvoice;
use Fleetbase\Ledger\Accounting\Listeners\QueueAccountingSync;
use Fleetbase\Ledger\Accounting\Services\SyncQueue;
use Fleetbase\Ledger\DTO\GatewayResponse;
use Fleetbase\Ledger\Events\InvoicePaid;
use Fleetbase\Ledger\Events\InvoicePaymentRecorded;
use Fleetbase\Ledger\Events\InvoiceSaved;
use Fleetbase\Ledger\Events\InvoiceSent;
use Fleetbase\Ledger\Events\InvoiceVoided;
use Fleetbase\Ledger\Events\RefundProcessed;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Models\AccountingSyncLog;
use Fleetbase\Ledger\Models\Gateway;
use Fleetbase\Ledger\Models\GatewayTransaction;
use Fleetbase\Ledger\Models\Invoice;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Container\Container;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

function accountingListener(?SyncQueue $queue = null): QueueAccountingSync
{
    return new QueueAccountingSync(World::$registry, $queue ?? World::queue());
}

/** The queue's rows as [action, local_type, local_uuid, state]. */
function accountingQueued(): array
{
    return AccountingSyncJob::query()->orderBy('id')->get()->map(fn (AccountingSyncJob $job) => [$job->action, $job->local_type, $job->local_uuid, $job->state])->all();
}

function accountingRefund(array $data = [], array $raw = [], array $stored = [], ?int $amount = 400, ?string $currency = 'USD'): RefundProcessed
{
    $transaction = new GatewayTransaction();
    $transaction->forceFill(['raw_response' => $stored]);

    return new RefundProcessed(GatewayResponse::success('re_1', GatewayResponse::EVENT_REFUND_PROCESSED, null, $amount, $currency, $raw, $data), new Gateway(), $transaction);
}

test('the listener hears the four invoice moments', function () {
    expect(QueueAccountingSync::EVENTS)->toBe([InvoiceSent::class, InvoiceSaved::class, InvoiceVoided::class, InvoicePaymentRecorded::class]);
});

test('sending an invoice queues it on every connection that syncs on send', function () {
    $connection = World::connection();
    $invoice    = World::invoice();

    accountingListener()->handle(new InvoiceSent($invoice));

    $job = AccountingSyncJob::query()->first();
    expect(accountingQueued())->toBe([['push_invoice', 'invoice', $invoice->uuid, 'queued']])
        ->and($job->connection_uuid)->toBe($connection->uuid)
        ->and($job->triggered_by)->toBe(AccountingSyncJob::TRIGGER_EVENT)
        ->and(World::$bus->jobs)->toHaveCount(1);

    // Sent again (a reminder): still one row.
    accountingListener()->handle(new InvoiceSent($invoice));
    expect(AccountingSyncJob::query()->count())->toBe(1);
});

test('only connections that are live, installed, able and set to sync on send take a sent invoice', function () {
    $second = new class extends Fleetbase\Ledger\Tests\Accounting\FakeAccountingProvider {
        public function key(): string
        {
            return 'slowbooks';
        }
    };
    $second->capabilities[Capability::PUSH_INVOICES] = false;
    World::$registry->register('slowbooks', $second);

    $paused = World::connection(['company_uuid' => 'c-paused', 'status' => AccountingConnection::STATUS_PAUSED]);
    $broken = World::connection(['company_uuid' => 'c-broken', 'status' => AccountingConnection::STATUS_NEEDS_RECONNECT]);
    World::connection(['company_uuid' => 'c-pending', 'status' => AccountingConnection::STATUS_PENDING]);
    World::connection(['company_uuid' => 'c-gone', 'status' => AccountingConnection::STATUS_DISCONNECTED]);
    World::connection(['company_uuid' => 'c-manual', 'settings' => ['trigger' => AccountingConnection::TRIGGER_MANUAL]]);
    World::connection(['company_uuid' => 'c-uninstalled', 'provider' => 'otherbooks']);
    World::connection(['company_uuid' => 'c-unable', 'provider' => 'slowbooks']);
    World::connection(['company_uuid' => 'c-other']);

    foreach (['c-paused', 'c-broken', 'c-pending', 'c-gone', 'c-manual', 'c-uninstalled', 'c-unable'] as $company) {
        accountingListener()->handle(new InvoiceSent(World::invoice(['company_uuid' => $company])));
    }
    accountingListener()->handle(new InvoiceSent(World::invoice(['company_uuid' => null])));

    $jobs = AccountingSyncJob::query()->orderBy('id')->get();
    expect($jobs->pluck('state', 'connection_uuid')->all())->toBe([$paused->uuid => 'queued', $broken->uuid => 'held']);
});

test('nothing is queued, and nothing is read, while no provider is installed', function () {
    World::connection();
    $listener = new QueueAccountingSync(new AccountingProviderRegistry(Container::getInstance()), World::queue());

    $listener->handle(new InvoiceSent(World::invoice()));

    expect(AccountingSyncJob::query()->count())->toBe(0);
});

test('saving an invoice only queues it where it already went', function () {
    $connection = World::connection();
    $new        = World::invoice();
    $synced     = World::invoice();
    $failed     = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $synced->uuid);
    World::link($connection, AccountingLink::TYPE_INVOICE, $failed->uuid, ['external_id' => null, 'state' => AccountingLink::STATE_FAILED]);

    foreach ([$new, $synced, $failed] as $invoice) {
        accountingListener()->handle(new InvoiceSaved($invoice));
    }
    expect(accountingQueued())->toBe([['push_invoice', 'invoice', $synced->uuid, 'queued'], ['push_invoice', 'invoice', $failed->uuid, 'queued']]);

    // A provider that takes no edits is not asked.
    World::$provider->capabilities[Capability::UPDATE_INVOICES] = false;
    $another                                                    = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $another->uuid);
    accountingListener()->handle(new InvoiceSaved($another));
    expect(AccountingSyncJob::query()->count())->toBe(2);
});

test('voiding an invoice queues a void where it is', function () {
    $connection = World::connection();
    $there      = World::invoice(['status' => 'void']);
    $never      = World::invoice(['status' => 'void']);
    $already    = World::invoice(['status' => 'void']);
    World::link($connection, AccountingLink::TYPE_INVOICE, $there->uuid);
    World::link($connection, AccountingLink::TYPE_INVOICE, $already->uuid, ['state' => AccountingLink::STATE_VOIDED]);

    foreach ([$there, $never, $already] as $invoice) {
        accountingListener()->handle(new InvoiceVoided($invoice, 'sent'));
    }

    expect(accountingQueued())->toBe([['void_invoice', 'invoice', $there->uuid, 'queued']]);
});

test('a payment is queued when its invoice is there or on its way, unless it came from there', function () {
    $connection = World::connection();
    $there      = World::invoice();
    $onItsWay   = World::invoice();
    $neither    = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $there->uuid);
    World::job($connection, ['local_uuid' => $onItsWay->uuid]);

    $paid = fn (Invoice $invoice, string $origin = 'manual') => tap(World::payment($invoice), fn ($payment) => accountingListener()->handle(new InvoicePaymentRecorded($invoice, $payment, $origin)));

    $first  = $paid($there);
    $second = $paid($onItsWay, 'gateway');
    $paid($neither);
    $paid($there, 'fakebooks');

    expect(AccountingSyncJob::query()->where('action', 'push_payment')->orderBy('id')->pluck('local_uuid')->all())->toBe([$first->uuid, $second->uuid]);
});

test('payments are not queued when the connection does not send them', function (array $settings, array $without) {
    $connection = World::connection(['settings' => $settings]);
    foreach ($without as $capability) {
        World::$provider->capabilities[$capability] = false;
    }
    $invoice = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);

    accountingListener()->handle(new InvoicePaymentRecorded($invoice, World::payment($invoice)));

    expect(AccountingSyncJob::query()->count())->toBe(0);
})->with([
    'turned off'          => [['push_payments' => false], []],
    'provider takes none' => [[], [Capability::PUSH_PAYMENTS]],
]);

test('an event it does not know, or a queue that breaks, never reaches whoever fired the event', function () {
    World::connection();
    $invoice = World::invoice();

    accountingListener()->handle(new InvoicePaid($invoice));
    expect(AccountingSyncJob::query()->count())->toBe(0);

    $broken = new class extends SyncQueue {
        public function enqueue(AccountingConnection $connection, string $action, ?string $localType = null, ?string $localUuid = null, string $triggeredBy = AccountingSyncJob::TRIGGER_EVENT, ?string $userUuid = null): AccountingSyncJob
        {
            throw new RuntimeException('the database went away');
        }
    };
    accountingListener($broken)->handle(new InvoiceSent($invoice));

    expect(World::logged('error'))->toBe(['[Accounting sync] An invoice event could not be queued.']);
});

test('a refund on a synced invoice is noted for a person to handle there', function (array $data, array $raw, array $stored, bool $byPublicId) {
    $connection = World::connection();
    $invoice    = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    $place = fn (array $where) => array_map(fn ($value) => is_array($value) ? array_map(fn () => $byPublicId ? $invoice->public_id : $invoice->uuid, $value) : ($byPublicId ? $invoice->public_id : $invoice->uuid), $where);

    (new NoteRefundOnSyncedInvoice(World::$registry))->handle(accountingRefund($place($data), $place($raw), $place($stored)));

    $log = AccountingSyncLog::query()->first();
    expect($log->level)->toBe('warning')
        ->and($log->connection_uuid)->toBe($connection->uuid)
        ->and($log->summary)->toBe("Invoice {$invoice->number} was refunded USD 4.00 in Ledger. Refunds are not synced: handle it manually in Fakebooks.")
        ->and(AccountingSyncJob::query()->count())->toBe(0);
})->with([
    'named in the response data'    => [['invoice_uuid' => 1], [], [], false],
    'named in the gateway metadata' => [[], ['metadata' => ['invoice_uuid' => 1]], [], true],
    'named in the raw response'     => [[], ['invoice_uuid' => 1], [], false],
    'named on the stored charge'    => [[], [], ['invoice_uuid' => 1], false],
    'named in the stored data'      => [[], [], ['data' => ['invoice_uuid' => 1]], true],
]);

test('a refund is not noted when there is nothing in an accounting system to correct', function () {
    $connection = World::connection();
    $notLinked  = World::invoice();
    $failed     = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $failed->uuid, ['external_id' => null, 'state' => AccountingLink::STATE_FAILED]);
    $orphaned = World::invoice();
    World::link($connection, AccountingLink::TYPE_INVOICE, $orphaned->uuid, ['connection_uuid' => 'gone']);
    $listener = new NoteRefundOnSyncedInvoice(World::$registry);

    $listener->handle(accountingRefund());
    $listener->handle(accountingRefund(['invoice_uuid' => 'no-such-invoice']));
    foreach ([$notLinked, $failed, $orphaned] as $invoice) {
        $listener->handle(accountingRefund(['invoice_uuid' => $invoice->uuid]));
    }

    expect(AccountingSyncLog::query()->count())->toBe(0)
        ->and(World::logged())->toBe([]);
});

test('a refund note names the provider by its key when it is no longer installed, and never throws', function () {
    $connection = World::connection(['provider' => 'otherbooks']);
    $invoice    = World::invoice(['currency' => 'EUR']);
    World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid);
    $listener = new NoteRefundOnSyncedInvoice(World::$registry);

    // The gateway did not say which currency: the invoice's is used.
    $listener->handle(accountingRefund(['invoice_uuid' => $invoice->uuid], [], [], 1250, null));
    expect(AccountingSyncLog::query()->first()->summary)->toBe("Invoice {$invoice->number} was refunded EUR 12.50 in Ledger. Refunds are not synced: handle it manually in otherbooks.");

    World::$capsule->getConnection('testing')->getSchemaBuilder()->drop('ledger_accounting_sync_logs');
    $listener->handle(accountingRefund(['invoice_uuid' => $invoice->uuid]));
    expect(World::logged('warning'))->toBe(['[Accounting sync] A refund could not be noted in the sync log.']);
});
