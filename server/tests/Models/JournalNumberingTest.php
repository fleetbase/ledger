<?php

use Fleetbase\Ledger\Models\Journal;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;

/**
 * Journal entries numbered per organisation, with the unique (company_uuid, number) index MySQL
 * reports by name, which SQLite can't: a trigger stands in for it.
 */
function bootJournalNumberingDatabase(): void
{
    $capsule    = new Capsule(Container::getInstance());
    $dispatcher = new Dispatcher(Container::getInstance());
    $database   = tempnam(sys_get_temp_dir(), 'ledger-journal-numbering-');
    $capsule->setEventDispatcher($dispatcher);
    Model::setEventDispatcher($dispatcher);
    Model::clearBootedModels();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'testing');
    $capsule->addConnection(['driver' => 'sqlite', 'database' => $database, 'prefix' => ''], 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('testing');
    Container::getInstance()->instance('db', $capsule->getDatabaseManager());
    Facade::clearResolvedInstance('db');

    $schema = $capsule->getConnection('testing')->getSchemaBuilder();
    $schema->create('ledger_journals', function (Blueprint $table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->unique();
        $table->string('_key')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('debit_account_uuid')->nullable();
        $table->string('credit_account_uuid')->nullable();
        $table->string('number')->nullable();
        $table->string('type')->nullable();
        $table->string('status')->nullable();
        $table->bigInteger('amount')->default(0);
        $table->date('entry_date')->nullable();
        $table->text('meta')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $capsule->getConnection('testing')->unprepared(<<<'SQL'
        CREATE TRIGGER ledger_journals_company_uuid_number_unique BEFORE INSERT ON ledger_journals
        WHEN NEW.number IS NOT NULL AND EXISTS (SELECT 1 FROM ledger_journals WHERE company_uuid = NEW.company_uuid AND number = NEW.number)
        BEGIN
            SELECT RAISE(ABORT, 'UNIQUE constraint failed: ledger_journals.ledger_journals_company_uuid_number_unique');
        END
        SQL);
}

/** Another request numbering an entry for the same organisation at the same moment. */
function journalNumberTakenElsewhere(string $companyUuid, string $number): void
{
    Capsule::table('ledger_journals')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $companyUuid, 'number' => $number, 'created_at' => now(), 'updated_at' => now()]);
}

function journalNumberingEntry(string $companyUuid, array $attributes = []): Journal
{
    return Journal::create(array_merge(['company_uuid' => $companyUuid, 'debit_account_uuid' => 'debit', 'credit_account_uuid' => 'credit', 'amount' => 100], $attributes));
}

beforeEach(function () {
    bootJournalNumberingDatabase();
    // Booted first, so its own numbering runs before a test's listeners.
    new Journal();
});

test('journal entries are numbered per organisation, one past the highest number used, deleted entries included', function () {
    $first  = journalNumberingEntry('company-a');
    $second = journalNumberingEntry('company-a');
    $second->delete();
    $other = journalNumberingEntry('company-b');
    Capsule::table('ledger_journals')->insert(['uuid' => 'manual', 'company_uuid' => 'company-a', 'number' => 'MANUAL-9']);

    expect([$first->number, $second->number, $other->number])->toBe(['JE-00001', 'JE-00002', 'JE-00001'])
        ->and($first->status)->toBe('posted')
        ->and(Journal::nextNumber('company-a'))->toBe('JE-00003')
        ->and(journalNumberingEntry('company-a')->number)->toBe('JE-00003');
});

test('an entry whose number another took first is given the next number and inserted', function () {
    $raced = false;
    Journal::creating(function (Journal $journal) use (&$raced) {
        if (!$raced) {
            $raced = true;
            journalNumberTakenElsewhere($journal->company_uuid, $journal->number);
        }
    });

    $journal = journalNumberingEntry('company-a');

    expect($journal->number)->toBe('JE-00002')
        ->and($journal->exists)->toBeTrue()
        ->and(Capsule::table('ledger_journals')->orderBy('number')->pluck('number')->all())->toBe(['JE-00001', 'JE-00002']);
});

test('numbering gives up after a few attempts, and a number the caller chose is never changed', function () {
    Journal::creating(function (Journal $journal) {
        if ($journal->company_uuid === 'company-busy') {
            journalNumberTakenElsewhere($journal->company_uuid, $journal->number);
        }
    });

    expect(fn () => journalNumberingEntry('company-busy'))->toThrow(UniqueConstraintViolationException::class)
        ->and(Capsule::table('ledger_journals')->where('company_uuid', 'company-busy')->count())->toBe(Journal::NUMBER_ATTEMPTS);

    journalNumberingEntry('company-a', ['number' => 'JE-00007']);
    expect(fn () => journalNumberingEntry('company-a', ['number' => 'JE-00007']))->toThrow(UniqueConstraintViolationException::class)
        ->and(journalNumberingEntry('company-a')->number)->toBe('JE-00008');

    journalNumberingEntry('company-a', ['public_id' => 'journal_taken']);
    expect(fn () => journalNumberingEntry('company-a', ['public_id' => 'journal_taken']))->toThrow(UniqueConstraintViolationException::class);
});
