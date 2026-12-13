<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: one-time OAuth state tokens. The provider's callback arrives with no session,
 * so the state carries who started the authorisation and for which company.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_oauth_states')) {
            return;
        }

        Schema::create('ledger_accounting_oauth_states', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // sha256 of the token sent to the provider as `state`; the token itself is never stored.
            $table->string('token_hash', 64)->unique();
            $table->char('company_uuid', 36);
            $table->char('user_uuid', 36)->nullable();
            $table->string('provider', 50);
            // Where in the console to send the browser once the callback is handled.
            $table->string('redirect_to', 2048)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_oauth_states');
    }
};
