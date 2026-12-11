<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting sync: token sets, one per company and provider, and a self-hosted instance's own app
 * credentials. Secrets are encrypted by the model and never leave through the API.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ledger_accounting_credentials')) {
            return;
        }

        Schema::create('ledger_accounting_credentials', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // Null for an instance's own app credentials (kind `app`), which belong to no company.
            $table->char('company_uuid', 36)->nullable()->index();
            $table->string('provider', 50);
            // 'token' (a user's access and refresh tokens) | 'app' (client id and secret, self-hosted)
            $table->string('kind', 20)->default('token');
            // The provider's id for whoever authorised: its user or its organisation.
            $table->string('subject', 191)->nullable();
            // All three are stored encrypted (the model casts them).
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('secrets')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('refreshed_at')->nullable();
            $table->json('scopes')->nullable();
            $table->json('meta')->nullable();
            // Core's base model soft-deletes, so every query on this table filters on this column.
            $table->softDeletes();
            $table->timestamps();

            $table->index(['provider', 'kind', 'company_uuid'], 'ledger_accounting_credentials_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounting_credentials');
    }
};
