<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: which Ledger record is which record in the accounting system. Kept in its own
 * table because Ledger rewrites an invoice's meta wholesale during refunds.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_links')) {
            return;
        }

        Schema::create('ledger_accounting_links', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('connection_uuid', 36);
            // 'customer' | 'invoice' | 'payment'
            $table->string('local_type', 60);
            $table->char('local_uuid', 36);
            // What the provider calls it: 'Contact', 'Invoice', 'Payment', ...
            $table->string('external_type', 60)->nullable();
            $table->string('external_id', 191)->nullable();
            $table->string('external_number', 191)->nullable();
            $table->text('external_url')->nullable();
            // sha256 of the last payload sent: an unchanged record is not sent again.
            $table->string('payload_hash', 64)->nullable();
            // The provider's own updated time when we last wrote: a later one means it was edited there.
            $table->timestamp('external_updated_at')->nullable();
            // 'local' (made here and sent) | 'provider' (made there and pulled; never sent back)
            $table->string('origin', 20)->default('local');
            // 'pending' | 'synced' | 'failed' | 'needs_attention' | 'out_of_sync' | 'skipped' | 'voided' | 'deleted_there'
            $table->string('state', 30)->default('pending');
            $table->text('state_reason')->nullable();
            // Whatever the provider needs to update the record later (line ids, sync tokens).
            $table->json('data')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['connection_uuid', 'local_type', 'local_uuid'], 'ledger_accounting_links_local_unique');
            $table->index(['connection_uuid', 'external_type', 'external_id'], 'ledger_accounting_links_external_index');
            $table->index(['local_type', 'local_uuid'], 'ledger_accounting_links_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_links');
    }
};
