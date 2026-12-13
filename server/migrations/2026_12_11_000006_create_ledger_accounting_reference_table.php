<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: the provider's lists (accounts, tax rates, currencies, organisation details),
 * cached for the mapping screens.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_reference')) {
            return;
        }

        Schema::create('ledger_accounting_reference', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('connection_uuid', 36);
            // 'account' | 'tax_rate' | 'currency' | 'organisation'
            $table->string('kind', 40);
            $table->string('external_id', 191);
            $table->string('code', 191)->nullable();
            $table->string('name', 255)->nullable();
            $table->string('type', 100)->nullable();
            $table->json('data')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('fetched_at')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['connection_uuid', 'kind', 'external_id'], 'ledger_accounting_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_reference');
    }
};
