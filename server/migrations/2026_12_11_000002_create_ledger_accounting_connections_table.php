<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: one connection per company and provider (a Xero organisation, a QuickBooks
 * company). Disconnecting keeps the row, so links and the log survive a reconnect.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_connections')) {
            return;
        }

        Schema::create('ledger_accounting_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->unique()->nullable();
            $table->char('company_uuid', 36)->index();
            $table->string('provider', 50);
            // 'pending' (choose an organisation) | 'connected' | 'needs_reconnect' | 'paused' | 'disconnected'
            $table->string('status', 30)->default('connected');
            $table->char('credential_uuid', 36)->nullable()->index();
            // The organisation in the accounting system (Xero tenant, QuickBooks realm).
            $table->string('external_id', 191)->nullable();
            $table->string('external_name', 255)->nullable();
            $table->string('country', 8)->nullable();
            $table->char('currency', 3)->nullable();
            // Provider-independent options: trigger, start date, contact rules, auto sync.
            $table->json('settings')->nullable();
            // Options only the provider understands (invoice status on arrival, for example).
            $table->json('provider_options')->nullable();
            // Ids the provider created there and must remember (an item it made for invoice lines).
            // Not user options: never in API output.
            $table->json('provider_state')->nullable();
            // The organisations an authorisation returned, while the user has yet to pick one.
            $table->json('pending_tenants')->nullable();
            $table->char('connected_by_uuid', 36)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_pulled_at')->nullable();
            // Set when the provider asks us to wait (daily limit): nothing is sent before it.
            $table->timestamp('paused_until')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['company_uuid', 'provider'], 'ledger_accounting_connections_company_provider_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_connections');
    }
};
