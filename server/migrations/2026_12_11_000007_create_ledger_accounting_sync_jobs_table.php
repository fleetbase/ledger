<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: the queue, one row per record to send or pull. The table is the source of
 * truth; the queued Laravel job only says "look at this row".
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_sync_jobs')) {
            return;
        }

        Schema::create('ledger_accounting_sync_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->unique()->nullable();
            $table->char('company_uuid', 36)->index();
            $table->char('connection_uuid', 36);
            // 'push_contact' | 'push_invoice' | 'void_invoice' | 'push_payment' | 'pull_payments'
            $table->string('action', 40);
            $table->string('local_type', 60)->nullable();
            $table->char('local_uuid', 36)->nullable();
            // 'queued' | 'running' | 'waiting' | 'held' | 'blocked' | 'succeeded' | 'skipped' | 'failed' | 'cancelled'
            $table->string('state', 30)->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            // 'retry' | 'wait' | 'reauthorise' | 'fix_mapping' | 'fix_record' | 'give_up'
            $table->string('error_class', 30)->nullable();
            $table->string('error_code', 100)->nullable();
            $table->text('error_message')->nullable();
            // 'event' | 'user' | 'schedule' | 'backfill'
            $table->string('triggered_by', 20)->default('event');
            $table->char('triggered_by_uuid', 36)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->index(['connection_uuid', 'state', 'next_attempt_at'], 'ledger_accounting_sync_jobs_due_index');
            $table->index(['local_type', 'local_uuid'], 'ledger_accounting_sync_jobs_record_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_sync_jobs');
    }
};
