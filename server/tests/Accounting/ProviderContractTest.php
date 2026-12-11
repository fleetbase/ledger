<?php

use Fleetbase\Ledger\Accounting\AbstractAccountingProvider;
use Fleetbase\Ledger\Accounting\AccountingProviderRegistry;
use Fleetbase\Ledger\Accounting\AccountingSyncException;
use Fleetbase\Ledger\Accounting\Capability;
use Fleetbase\Ledger\Accounting\DTO\AuthorizationResult;
use Fleetbase\Ledger\Accounting\DTO\SyncError;
use Fleetbase\Ledger\Accounting\DTO\TokenSet;
use Fleetbase\Ledger\Accounting\ReferenceKind;
use Fleetbase\Ledger\Models\AccountingCredential;
use Fleetbase\Ledger\Models\AccountingLink;
use Fleetbase\Ledger\Tests\Accounting\AccountingSyncWorld as World;
use Illuminate\Container\Container;

/** A provider that writes only what it must: everything else is the base class's default. */
class AccountingBareProvider extends AbstractAccountingProvider
{
    public function key(): string
    {
        return 'barebooks';
    }

    public function label(): string
    {
        return 'Barebooks';
    }

    public function authorizeUrl(string $state, string $redirectUri): string
    {
        return 'https://barebooks.test/authorize?state=' . $state;
    }

    public function handleCallback(array $query, string $redirectUri): AuthorizationResult
    {
        return new AuthorizationResult(new TokenSet('access'), []);
    }

    public function refresh(AccountingCredential $credential): TokenSet
    {
        return new TokenSet('access');
    }
}

beforeEach(fn () => World::boot());
afterEach(fn () => World::tearDown());

test('a provider that writes only the connection gets safe defaults for everything else', function () {
    $provider   = new AccountingBareProvider();
    $connection = World::connection(['provider' => 'barebooks']);
    $invoice    = World::invoice();
    $payment    = World::payment($invoice);
    $link       = World::link($connection, AccountingLink::TYPE_INVOICE, $invoice->uuid, ['external_url' => 'https://barebooks.test/inv-1', 'data' => ['line_ids' => ['a', 'b']]]);
    $refused    = function (Closure $call): array {
        try {
            $call();
        } catch (AccountingSyncException $e) {
            return [$e->error->class, $e->error->code, $e->getMessage()];
        }

        return [];
    };

    expect($provider->capabilities())->toBe([])
        ->and($provider->credentialFields())->toBe([])
        ->and($provider->isConfigured())->toBeTrue()
        ->and($provider->disconnect($connection))->toBeNull()
        ->and($provider->fetchReferenceData($connection, ReferenceKind::ACCOUNT))->toBe([])
        ->and($provider->pullPayments($connection, now()))->toBe([])
        ->and($provider->deepLink($connection, $link))->toBe('https://barebooks.test/inv-1')
        // What it cannot do is refused for good, never retried.
        ->and($refused(fn () => $provider->pushContact($connection, $invoice->customer)))->toBe([SyncError::GIVE_UP, 'unsupported', 'Barebooks sync does not support customers.'])
        ->and($refused(fn () => $provider->pushInvoice($connection, $invoice, $link)))->toBe([SyncError::GIVE_UP, 'unsupported', 'Barebooks sync does not support invoices.'])
        ->and($refused(fn () => $provider->voidInvoice($connection, $invoice, $link)))->toBe([SyncError::GIVE_UP, 'unsupported', 'Barebooks sync does not support voiding invoices.'])
        ->and($refused(fn () => $provider->pushPayment($connection, $payment, $invoice, $link)))->toBe([SyncError::GIVE_UP, 'unsupported', 'Barebooks sync does not support payments.']);

    // Anything it throws without saying what it means is worth another try.
    $named   = $provider->classify(new RuntimeException('Connection reset'));
    $unnamed = $provider->classify(new RuntimeException(''));
    expect([$named->class, $named->message])->toBe([SyncError::RETRY, 'Connection reset'])
        ->and([$unnamed->class, $unnamed->message])->toBe([SyncError::RETRY, 'RuntimeException'])
        // What a provider kept on a link, and a connection's queue.
        ->and($link->stored('line_ids'))->toBe(['a', 'b'])
        ->and($link->stored('missing', 'fallback'))->toBe('fallback')
        ->and($connection->syncJobs()->count())->toBe(0);

    World::job($connection);
    expect($connection->syncJobs()->count())->toBe(1);
});

test('the registry builds a provider when it is first asked for, and says what is wrong with a key', function () {
    $registry = new AccountingProviderRegistry(Container::getInstance());

    expect($registry->register('barebooks', AccountingBareProvider::class))->toBe($registry)
        ->and($registry->has('barebooks'))->toBeTrue()
        ->and($registry->has('otherbooks'))->toBeFalse()
        ->and($registry->get('barebooks'))->toBeInstanceOf(AccountingBareProvider::class)
        ->and($registry->get('barebooks'))->toBe($registry->get('barebooks'))
        ->and($registry->describe())->toBe([[
            'key'               => 'barebooks',
            'label'             => 'Barebooks',
            'capabilities'      => array_fill_keys(Capability::ALL, false),
            'configured'        => true,
            'credential_fields' => [],
        ]])
        ->and(fn () => $registry->get('otherbooks'))->toThrow(InvalidArgumentException::class, 'No accounting provider is registered as [otherbooks].')
        ->and(fn () => $registry->register('wrong', stdClass::class))->toThrow(InvalidArgumentException::class, 'Accounting provider [stdClass] must implement')
        ->and($registry->keys())->toBe(['barebooks']);
});
