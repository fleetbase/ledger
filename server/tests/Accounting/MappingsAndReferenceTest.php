<?php

use Fleetbase\Ledger\Accounting\AccountingMappings;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\DTO\ReferenceItem;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\Jobs\ProcessAccountingSyncJob;
use Fleetbase\Ledger\Accounting\Jobs\RefreshAccountingReference;
use Fleetbase\Ledger\Accounting\MappingKind;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingConnection;
use Fleetbase\Ledger\Models\AccountingMapping;
use Fleetbase\Ledger\Models\AccountingReference;
use Fleetbase\Ledger\Models\AccountingSyncJob;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Fleetbase\Ledger\Tests\Accounting\FakeMappingNeedsProvider;

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

/** What a mapping lookup throws, as [class, code, message]; null when it does not throw. */
function accountingMappingError(callable $lookup): ?array
{
    try {
        $lookup();
    } catch (AccountingSyncException $e) {
        return [$e->error->class, $e->error->code, $e->getMessage()];
    }

    return null;
}

test('a mapping that was not chosen stops the record with a sentence saying what to choose', function () {
    $mappings = AccountingMappings::for(World::connection());

    expect(accountingMappingError(fn () => $mappings->salesAccount()))->toBe([SyncError::FIX_MAPPING, 'unmapped_sales_account', 'Choose a sales account'])
        ->and(accountingMappingError(fn () => $mappings->paymentAccount('cash')))->toBe([SyncError::FIX_MAPPING, 'unmapped_payment_account', 'Choose an account for cash payments'])
        ->and(accountingMappingError(fn () => $mappings->paymentAccount('bank_transfer'))[2])->toBe('Choose an account for bank transfer payments')
        ->and(accountingMappingError(fn () => $mappings->paymentAccount('mobile-money'))[2])->toBe('Choose an account for mobile money payments')
        ->and(accountingMappingError(fn () => $mappings->paymentAccount())[2])->toBe('Choose a default payment account')
        ->and(accountingMappingError(fn () => $mappings->taxRate(7.5)))->toBe([SyncError::FIX_MAPPING, 'unmapped_tax_rate', 'Map tax 7.5%'])
        ->and(accountingMappingError(fn () => $mappings->taxRate('20.00'))[2])->toBe('Map tax 20%');
});

test('mappings resolve by kind and key, with the default payment account behind every method', function () {
    $connection = World::connection();
    $sales      = World::mapping($connection, MappingKind::SALES_ACCOUNT, '', 'acc-200');
    $default    = World::mapping($connection, MappingKind::PAYMENT_ACCOUNT, '', 'acc-090', ['is_default' => true]);
    $cash       = World::mapping($connection, MappingKind::PAYMENT_ACCOUNT, 'cash', 'acc-091');
    $tax        = World::mapping($connection, MappingKind::TAX_RATE, '7.5', 'tax-out');
    World::mapping(World::connection(['company_uuid' => 'company-2']), MappingKind::TAX_RATE, '20', 'tax-other');
    $mappings = AccountingMappings::for($connection);

    expect($mappings->salesAccount()->uuid)->toBe($sales->uuid)
        ->and($mappings->paymentAccount('cash')->uuid)->toBe($cash->uuid)
        ->and($mappings->paymentAccount('cheque')->uuid)->toBe($default->uuid)
        ->and($mappings->paymentAccount()->uuid)->toBe($default->uuid)
        ->and($mappings->taxRate('7.50')->uuid)->toBe($tax->uuid)
        ->and($mappings->taxRate(7.5)->external_id)->toBe('tax-out')
        ->and($mappings->find(MappingKind::TAX_RATE, '20'))->toBeNull()
        ->and(accountingMappingError(fn () => $mappings->taxRate(20))[2])->toBe('Map tax 20%');
});

test('a tax percentage becomes a key without trailing zeros', function () {
    expect(AccountingMappings::taxKey(7.5))->toBe('7.5')
        ->and(AccountingMappings::taxKey('7.50'))->toBe('7.5')
        ->and(AccountingMappings::taxKey('20.00'))->toBe('20')
        ->and(AccountingMappings::taxKey(0))->toBe('0')
        ->and(AccountingMappings::taxKey('-0.00'))->toBe('0')
        ->and(AccountingMappings::taxKey('8.875'))->toBe('8.875')
        ->and(AccountingMappings::taxKey(''))->toBe('0');
});

test('a mapping to something archived there says so instead of resolving', function () {
    $connection = World::connection();
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-200', ['active' => false]);
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-091', ['active' => false]);
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-090');
    World::referenceRow($connection, ReferenceKind::TAX_RATE, 'tax-out', ['active' => false]);
    // The same id as an archived account, but in another list: not archived.
    World::referenceRow($connection, ReferenceKind::TAX_RATE, 'acc-090', ['active' => false]);
    World::mapping($connection, MappingKind::SALES_ACCOUNT, '', 'acc-200', ['label' => 'Sales', 'external_code' => '200']);
    World::mapping($connection, MappingKind::PAYMENT_ACCOUNT, 'cash', 'acc-091', ['external_code' => '091']);
    World::mapping($connection, MappingKind::PAYMENT_ACCOUNT, '', 'acc-090');
    $tax      = World::mapping($connection, MappingKind::TAX_RATE, '20', 'tax-out');
    $mappings = AccountingMappings::for($connection);

    expect(accountingMappingError(fn () => $mappings->salesAccount())[2])->toBe('Sales is no longer available there. Choose a sales account')
        // The method's own account is archived: it does not quietly fall back to the default.
        ->and(accountingMappingError(fn () => $mappings->paymentAccount('cash'))[2])->toBe('091 is no longer available there. Choose an account for cash payments')
        ->and($mappings->paymentAccount('cheque')->external_id)->toBe('acc-090')
        ->and(accountingMappingError(fn () => $mappings->taxRate(20))[2])->toBe('The mapped tax rate is no longer available there. Map tax 20%')
        ->and($mappings->isArchived($tax))->toBeTrue()
        ->and($mappings->find(MappingKind::TAX_RATE, '20')->uuid)->toBe($tax->uuid);
});

test('a provider can say a connection does not need a kind of mapping', function () {
    $provider = new FakeMappingNeedsProvider();
    World::boot($provider);
    $connection      = World::connection();
    $provider->needs = ['tax_rates' => false, 'payment_accounts' => false];
    $mappings        = AccountingMappings::for($connection);

    expect($mappings->needs(MappingKind::TAX_RATE))->toBeFalse()
        ->and($mappings->needs(MappingKind::PAYMENT_ACCOUNT))->toBeFalse()
        ->and($mappings->needs(MappingKind::SALES_ACCOUNT))->toBeTrue()
        ->and($mappings->needs('something_else'))->toBeTrue()
        ->and($mappings->taxRate(20))->toBeNull()
        ->and($mappings->paymentAccount('cash'))->toBeNull()
        ->and(accountingMappingError(fn () => $mappings->salesAccount())[2])->toBe('Choose a sales account');

    // What was chosen anyway is still handed back.
    World::mapping($connection, MappingKind::TAX_RATE, '20', 'tax-out');
    expect(AccountingMappings::for($connection)->taxRate(20)->external_id)->toBe('tax-out')
        ->and(World::mappings()->needed($connection))->toBe(['sales_account' => true, 'payment_methods' => [], 'tax_rates' => []])
        ->and(array_column(World::mappings()->missing($connection), 'kind'))->toBe([MappingKind::SALES_ACCOUNT]);

    $provider->needs = ['sales_account' => false, 'payment_accounts' => false, 'tax_rates' => false];
    expect(World::mappings()->needed($connection)['sales_account'])->toBeFalse()
        ->and(World::mappings()->missing($connection))->toBe([])
        ->and(AccountingMappings::for($connection)->salesAccount())->toBeNull();

    // A connection whose provider is not installed needs everything, as far as Ledger can tell.
    expect(AccountingMappings::for(World::connection(['company_uuid' => 'company-2', 'provider' => 'otherbooks']))->needs(MappingKind::TAX_RATE))->toBeTrue();
});

test('the mapping screen is offered every payment method and every tax rate the company uses', function () {
    $connection = World::connection();
    $invoice    = World::invoice([], [
        ['description' => 'A', 'amount' => 100, 'tax_rate' => 20],
        ['description' => 'B', 'amount' => 100, 'tax_rate' => 7.5],
        ['description' => 'C', 'amount' => 100, 'tax_rate' => 0],
        ['description' => 'D', 'amount' => 100, 'tax_rate' => 20],
    ]);
    World::invoice(['company_uuid' => 'company-2'], [['description' => 'X', 'amount' => 100, 'tax_rate' => 13]]);
    World::payment($invoice, ['payment_method' => 'mobile_money']);
    World::payment($invoice, ['payment_method' => 'fakebooks', 'meta' => ['origin' => 'fakebooks']]);
    World::payment($invoice, ['payment_method' => 'wire', 'company_uuid' => 'company-2']);
    World::payment($invoice, ['payment_method' => 'voucher', 'type' => 'refund']);

    $needed = World::mappings()->needed($connection);

    expect($needed['sales_account'])->toBeTrue()
        ->and($needed['tax_rates'])->toBe(['0', '7.5', '20'])
        ->and(array_column($needed['payment_methods'], 'key'))->toBe(['bank_transfer', 'cash', 'cheque', 'credit_card', 'debit_card', 'paypal', 'stripe', 'other', 'mobile_money'])
        ->and(collect($needed['payment_methods'])->firstWhere('key', 'mobile_money')['label'])->toBe('Mobile Money')
        ->and(collect($needed['payment_methods'])->firstWhere('key', 'cash')['label'])->toBe('Cash');
});

test('what is still missing is listed until it is chosen, and a default covers every payment method', function () {
    $connection = World::connection();
    World::invoice([], [['description' => 'A', 'amount' => 100, 'tax_rate' => 20]]);

    $missing = World::mappings()->missing($connection);
    expect($missing[0])->toBe(['kind' => MappingKind::SALES_ACCOUNT, 'local_key' => '', 'message' => 'Choose a sales account'])
        ->and(collect($missing)->where('kind', MappingKind::PAYMENT_ACCOUNT))->toHaveCount(8)
        ->and(end($missing))->toBe(['kind' => MappingKind::TAX_RATE, 'local_key' => '20', 'message' => 'Map tax 20%']);

    World::mappings()->save($connection, [
        ['kind' => MappingKind::SALES_ACCOUNT, 'local_key' => 'ignored', 'external_id' => 'acc-200', 'external_code' => '200', 'label' => 'Sales'],
        ['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => '', 'external_id' => 'acc-090'],
    ]);

    expect(World::mappings()->missing($connection))->toBe([['kind' => MappingKind::TAX_RATE, 'local_key' => '20', 'message' => 'Map tax 20%']]);
});

test('saving mappings creates, updates and removes rows and lets blocked jobs go', function () {
    $connection = World::connection();
    $blocked    = World::job($connection, ['state' => AccountingSyncJob::STATE_BLOCKED, 'error_class' => SyncError::FIX_MAPPING, 'error_message' => 'Choose a sales account']);
    $failed     = World::job($connection, ['state' => AccountingSyncJob::STATE_FAILED]);

    $saved = World::mappings()->save($connection, [
        ['kind' => MappingKind::SALES_ACCOUNT, 'local_key' => 'whatever', 'external_id' => ' acc-200 ', 'external_code' => '200', 'label' => 'Sales'],
        ['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => '', 'external_id' => 'acc-090', 'label' => ['not', 'text']],
        ['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => 'cash', 'external_id' => 'acc-091'],
        ['kind' => MappingKind::TAX_RATE, 'local_key' => '7.50', 'external_id' => 'tax-out'],
    ]);

    expect($saved->map(fn (AccountingMapping $m) => [$m->kind, $m->local_key, $m->external_id, $m->external_code, $m->label, $m->is_default])->all())->toBe([
        [MappingKind::PAYMENT_ACCOUNT, '', 'acc-090', null, null, true],
        [MappingKind::PAYMENT_ACCOUNT, 'cash', 'acc-091', null, null, false],
        [MappingKind::SALES_ACCOUNT, '', 'acc-200', '200', 'Sales', false],
        [MappingKind::TAX_RATE, '7.5', 'tax-out', null, null, false],
    ])
        ->and($saved->first()->company_uuid)->toBe(World::COMPANY)
        ->and($blocked->refresh()->state)->toBe(AccountingSyncJob::STATE_QUEUED)
        ->and($blocked->error_message)->toBeNull()
        ->and($failed->refresh()->state)->toBe(AccountingSyncJob::STATE_FAILED)
        ->and(array_map(fn ($job) => $job->syncJobUuid, World::$bus->of(ProcessAccountingSyncJob::class)))->toBe([$blocked->uuid]);

    // Change one, remove one, and remove one that was never there.
    $saved = World::mappings()->save($connection, [
        ['kind' => MappingKind::SALES_ACCOUNT, 'external_id' => 'acc-400'],
        ['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => 'cash', 'external_id' => ''],
        ['kind' => MappingKind::TAX_RATE, 'local_key' => '20', 'external_id' => null],
    ]);

    expect($saved->pluck('external_id', 'kind')->all())->toBe([MappingKind::PAYMENT_ACCOUNT => 'acc-090', MappingKind::SALES_ACCOUNT => 'acc-400', MappingKind::TAX_RATE => 'tax-out'])
        ->and(World::$capsule->table('ledger_accounting_mappings')->count())->toBe(3);

    // A removed mapping can be chosen again: its row is gone, not soft-deleted in the way.
    World::mappings()->save($connection, [['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => 'cash', 'external_id' => 'acc-092']]);
    expect(AccountingMappings::for($connection)->paymentAccount('cash')->external_id)->toBe('acc-092');
});

test('a save is refused as a whole when one row is wrong', function () {
    $connection = World::connection();
    $good       = ['kind' => MappingKind::SALES_ACCOUNT, 'external_id' => 'acc-200'];

    expect(fn () => World::mappings()->save($connection, [$good, ['kind' => 'cost_centre', 'external_id' => 'x']]))->toThrow(InvalidArgumentException::class, '[cost_centre] is not a kind of mapping.')
        ->and(fn () => World::mappings()->save($connection, [$good, ['external_id' => 'x']]))->toThrow(InvalidArgumentException::class, '[] is not a kind of mapping.')
        ->and(fn () => World::mappings()->save($connection, [$good, ['kind' => MappingKind::TAX_RATE, 'local_key' => 'vat', 'external_id' => 'x']]))->toThrow(InvalidArgumentException::class, 'A tax rate mapping needs the tax percentage it is for.')
        ->and(World::$capsule->table('ledger_accounting_mappings')->count())->toBe(0);
});

test('a choice is checked against the cached list once that list exists', function () {
    $connection = World::connection();
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-200', ['code' => '200', 'name' => 'Sales']);
    World::referenceRow($connection, ReferenceKind::ACCOUNT, 'acc-300', ['code' => '300', 'name' => 'Old sales', 'active' => false]);

    expect(fn () => World::mappings()->save($connection, [['kind' => MappingKind::SALES_ACCOUNT, 'external_id' => 'acc-999', 'label' => 'Ghost']]))
        ->toThrow(InvalidArgumentException::class, 'Ghost is not in the list from the provider. Refresh the list and choose again.')
        ->and(fn () => World::mappings()->save($connection, [['kind' => MappingKind::SALES_ACCOUNT, 'external_id' => 'acc-999']]))
        ->toThrow(InvalidArgumentException::class, 'acc-999 is not in the list')
        ->and(fn () => World::mappings()->save($connection, [['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => 'cash', 'external_id' => 'acc-300', 'external_code' => '300']]))
        ->toThrow(InvalidArgumentException::class, '300 is no longer available there. Choose another.');

    // Code and label come from the list when the console sent none; what it sent is kept.
    $saved = World::mappings()->save($connection, [
        ['kind' => MappingKind::SALES_ACCOUNT, 'external_id' => 'acc-200'],
        ['kind' => MappingKind::PAYMENT_ACCOUNT, 'local_key' => 'cash', 'external_id' => 'acc-200', 'label' => 'Till'],
        // No tax rates cached yet: nothing to check this one against.
        ['kind' => MappingKind::TAX_RATE, 'local_key' => 20, 'external_id' => 'tax-anything'],
    ]);

    expect($saved->firstWhere('kind', MappingKind::SALES_ACCOUNT)->only(['external_code', 'label']))->toBe(['external_code' => '200', 'label' => 'Sales'])
        ->and($saved->firstWhere('kind', MappingKind::PAYMENT_ACCOUNT)->only(['external_code', 'label']))->toBe(['external_code' => '200', 'label' => 'Till'])
        ->and($saved->firstWhere('kind', MappingKind::TAX_RATE)->external_id)->toBe('tax-anything');
});

test('refreshing fetches every list, updates what changed and keeps what vanished as inactive', function () {
    $connection                 = World::connection(['external_name' => 'org-1', 'country' => null, 'currency' => null]);
    World::$provider->reference = [
        ReferenceKind::ACCOUNT      => [new ReferenceItem('acc-200', 'Sales', '200', 'REVENUE', true, ['tax_type' => 'OUTPUT']), new ReferenceItem('acc-090', 'Bank', '090', 'BANK')],
        ReferenceKind::TAX_RATE     => [new ReferenceItem('tax-out', '20% VAT', 'OUTPUT2', null, true, ['rate' => 20])],
        ReferenceKind::ORGANISATION => [new ReferenceItem('org-1', 'Acme Books Ltd', null, null, true, ['country' => 'GB', 'currency' => 'GBP'])],
    ];

    expect(World::reference()->refresh($connection))->toBe(4)
        ->and(array_map(fn ($call) => $call['arguments'][1], World::$provider->callsTo('fetchReferenceData')))->toBe(ReferenceKind::ALL)
        ->and($connection->refresh()->only(['external_name', 'country', 'currency']))->toBe(['external_name' => 'Acme Books Ltd', 'country' => 'GB', 'currency' => 'GBP']);

    $accounts = World::reference()->list($connection, ReferenceKind::ACCOUNT);
    expect($accounts->map(fn (AccountingReference $row) => [$row->external_id, $row->code, $row->name, $row->type, $row->active, $row->data])->all())->toBe([
        ['acc-090', '090', 'Bank', 'BANK', true, null],
        ['acc-200', '200', 'Sales', 'REVENUE', true, ['tax_type' => 'OUTPUT']],
    ])
        ->and(World::reference()->list($connection))->toHaveCount(4)
        ->and(World::reference()->list($connection, ''))->toHaveCount(4)
        ->and(World::reference()->fetchedAt($connection))->not->toBeNull()
        ->and(World::reference()->fetchedAt($connection, ReferenceKind::CURRENCY))->toBeNull();

    // Next time the bank account is gone and the sales account was renamed.
    World::$provider->reference[ReferenceKind::ACCOUNT] = [new ReferenceItem('acc-200', 'Sales income', '200', 'REVENUE'), new ReferenceItem('acc-400', 'Freight', '400', 'REVENUE')];
    expect(World::reference()->refresh($connection, ReferenceKind::ACCOUNT))->toBe(2)
        ->and(World::$provider->callsTo('fetchReferenceData'))->toHaveCount(5);

    $accounts = World::reference()->list($connection, ReferenceKind::ACCOUNT)->keyBy('external_id');
    expect($accounts)->toHaveCount(3)
        ->and($accounts['acc-090']->active)->toBeFalse()
        ->and($accounts['acc-200']->name)->toBe('Sales income')
        ->and($accounts['acc-200']->data)->toBeNull()
        ->and($accounts['acc-400']->active)->toBeTrue()
        ->and(World::reference()->list($connection, ReferenceKind::TAX_RATE)->first()->active)->toBeTrue();
});

test('the organisation list only describes the connection when it is clear which one it is', function () {
    $connection = World::connection(['external_name' => 'Acme Books', 'country' => 'US']);

    // Two organisations, neither the connected one: nothing to go on.
    World::$provider->reference = [ReferenceKind::ORGANISATION => [new ReferenceItem('org-8', 'Other'), new ReferenceItem('org-9', 'Another')]];
    World::reference()->refresh($connection, ReferenceKind::ORGANISATION);
    expect($connection->refresh()->external_name)->toBe('Acme Books');

    // One organisation under another id (some providers key it differently): it is the one. Empty values change nothing.
    World::$provider->reference = [ReferenceKind::ORGANISATION => [new ReferenceItem('short-code', 'Acme Books (UK)', null, null, true, ['country' => '', 'currency' => 'GBP'])]];
    World::reference()->refresh($connection, ReferenceKind::ORGANISATION);
    expect($connection->refresh()->only(['external_name', 'country', 'currency']))->toBe(['external_name' => 'Acme Books (UK)', 'country' => 'US', 'currency' => 'GBP']);
});

test('a refresh that fails is classified, and a provider that refuses the tokens marks the connection', function () {
    $connection = World::connection();

    expect(fn () => World::reference()->refresh($connection, 'journals'))->toThrow(InvalidArgumentException::class, '[journals] is not a list Ledger keeps.');

    World::$provider->fail('fetchReferenceData', new RuntimeException('502 from the provider'));
    try {
        World::reference()->refresh($connection);
        $this->fail('The refresh went through.');
    } catch (AccountingSyncException $e) {
        expect($e->error->class)->toBe(SyncError::RETRY)->and($e->getMessage())->toBe('502 from the provider');
    }
    expect($connection->refresh()->status)->toBe(AccountingConnection::STATUS_CONNECTED);

    World::$provider->fail('fetchReferenceData', AccountingSyncException::reauthorise('The connection was revoked.'));
    expect(fn () => World::reference()->refresh($connection))->toThrow(AccountingSyncException::class, 'The connection was revoked.')
        ->and($connection->refresh()->status)->toBe(AccountingConnection::STATUS_NEEDS_RECONNECT);
});

test('a refresh renews a token that is about to run out before it asks for anything', function () {
    $connection = World::connection([], new TokenSet('old', 'r-old', now()->subMinute()));

    World::reference()->refresh($connection, ReferenceKind::CURRENCY);

    expect(array_column(World::$provider->calls, 'method'))->toBe(['refresh', 'fetchReferenceData'])
        ->and($connection->credential->access_token)->toBe('access-2');
});

test('the lists are fetched in the background after connecting, and a failure there only leaves a log line', function () {
    $connection                 = World::connection();
    World::$provider->reference = [ReferenceKind::CURRENCY => [new ReferenceItem('USD', 'US Dollar', 'USD')]];

    (new RefreshAccountingReference($connection->uuid))->handle(World::reference());
    expect(World::reference()->list($connection)->pluck('external_id')->all())->toBe(['USD']);

    World::$provider->fail('fetchReferenceData', new RuntimeException('timeout'));
    (new RefreshAccountingReference($connection->uuid))->handle(World::reference());
    expect(World::logged('warning'))->toBe(['[Accounting sync] The provider lists could not be fetched after connecting.']);

    // Gone or no longer connected by the time the job runs: nothing to do.
    $calls = count(World::$provider->calls);
    $connection->forceFill(['status' => AccountingConnection::STATUS_PENDING])->save();
    (new RefreshAccountingReference($connection->uuid))->handle(World::reference());
    (new RefreshAccountingReference('no-such-connection'))->handle(World::reference());
    expect(World::$provider->calls)->toHaveCount($calls);
});
