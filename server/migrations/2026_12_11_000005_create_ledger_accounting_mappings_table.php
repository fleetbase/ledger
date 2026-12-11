<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: the user's mapping choices (sales account, an account per payment method, a
 * tax rate per tax percentage).
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_mappings')) {
            return;
        }

        Schema::create('ledger_accounting_mappings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('connection_uuid', 36);
            // 'sales_account' | 'payment_account' | 'tax_rate'
            $table->string('kind', 40);
            // What is mapped: a payment method key, a tax percentage ('7.5'), or '' for the default.
            $table->string('local_key', 191)->default('');
            $table->string('external_id', 191)->nullable();
            $table->string('external_code', 191)->nullable();
            $table->string('label', 255)->nullable();
            $table->boolean('is_default')->default(false);
            $table->json('data')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['connection_uuid', 'kind', 'local_key'], 'ledger_accounting_mappings_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_mappings');
    }
};
