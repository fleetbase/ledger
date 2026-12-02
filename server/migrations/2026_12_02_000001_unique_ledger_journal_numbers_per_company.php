<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Journal entry numbers (JE-00001, ...) count per organisation, but `number` was unique across
 * every organisation, so the second organisation to post its first entry was refused. The
 * number becomes unique within an organisation: (company_uuid, number).
 *
 * Nothing is renumbered. If an organisation already holds the same number twice, the migration
 * stops and names them, so they can be looked at before it runs again.
 */
return new class extends Migration
{
    protected string $table     = 'ledger_journals';
    protected string $global    = 'ledger_journals_number_unique';
    protected string $composite = 'ledger_journals_company_uuid_number_unique';

    public function up(): void
    {
        if (!Schema::hasTable($this->table) || !Schema::hasColumn($this->table, 'number')) {
            return;
        }

        $duplicates = DB::table($this->table)
            ->select('company_uuid', 'number', DB::raw('COUNT(*) as entries'))
            ->whereNotNull('number')
            ->groupBy('company_uuid', 'number')
            ->havingRaw('COUNT(*) > 1')
            ->limit(50)
            ->get();

        if ($duplicates->isNotEmpty()) {
            $list = $duplicates->map(fn ($row) => ($row->company_uuid ?? 'no company') . ' ' . $row->number . ' (' . $row->entries . ')')->implode(', ');

            throw new RuntimeException('Journal numbers are repeated within an organisation, so they cannot be made unique per organisation. Look at these first: ' . $list);
        }

        $hasGlobal    = $this->hasIndex($this->global);
        $hasComposite = $this->hasIndex($this->composite);

        Schema::table($this->table, function (Blueprint $table) use ($hasGlobal, $hasComposite) {
            if ($hasGlobal) {
                $table->dropUnique($this->global);
            }
            if (!$hasComposite) {
                $table->unique(['company_uuid', 'number'], $this->composite);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable($this->table) || !Schema::hasColumn($this->table, 'number')) {
            return;
        }

        $duplicates = DB::table($this->table)
            ->select('number', DB::raw('COUNT(*) as entries'))
            ->whereNotNull('number')
            ->groupBy('number')
            ->havingRaw('COUNT(*) > 1')
            ->limit(50)
            ->get();

        if ($duplicates->isNotEmpty()) {
            $list = $duplicates->map(fn ($row) => $row->number . ' (' . $row->entries . ')')->implode(', ');

            throw new RuntimeException('Organisations share journal numbers, so they cannot be made unique across all organisations again: ' . $list);
        }

        $hasGlobal    = $this->hasIndex($this->global);
        $hasComposite = $this->hasIndex($this->composite);

        Schema::table($this->table, function (Blueprint $table) use ($hasGlobal, $hasComposite) {
            if ($hasComposite) {
                $table->dropUnique($this->composite);
            }
            if (!$hasGlobal) {
                $table->unique('number', $this->global);
            }
        });
    }

    protected function hasIndex(string $name): bool
    {
        return collect(Schema::getIndexes($this->table))->contains(fn ($index) => strtolower($index['name']) === strtolower($name));
    }
};
