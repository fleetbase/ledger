<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: every attempt, for the log the user reads. Pruned after 90 days.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_sync_logs')) {
            return;
        }

        Schema::create('ledger_accounting_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->char('company_uuid', 36)->index();
            $table->char('connection_uuid', 36)->index();
            $table->char('sync_job_uuid', 36)->nullable()->index();
            // 'info' | 'warning' | 'error'
            $table->string('level', 10)->default('info');
            $table->string('summary', 500);
            $table->unsignedInteger('attempt')->nullable();
            $table->unsignedSmallInteger('provider_status')->nullable();
            $table->text('provider_body')->nullable();
            $table->string('correlation_id', 191)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->index(['connection_uuid', 'created_at'], 'ledger_accounting_sync_logs_recent_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_sync_logs');
    }
};
