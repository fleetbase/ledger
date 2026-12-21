<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What was done with an invoice that its own dates do not say: every email of it, to whom and by
 * whom. And whether an invoice is followed by automatic reminders: null follows the company's setting.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('ledger_invoice_activities')) {
            Schema::create('ledger_invoice_activities', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->char('company_uuid', 36)->nullable()->index();
                $table->char('invoice_uuid', 36)->index();
                $table->char('user_uuid', 36)->nullable();
                $table->string('event', 40);
                $table->json('meta')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn('ledger_invoices', 'remind')) {
            Schema::table('ledger_invoices', function (Blueprint $table) {
                $table->boolean('remind')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_invoice_activities');
        if (Schema::hasColumn('ledger_invoices', 'remind')) {
            Schema::table('ledger_invoices', function (Blueprint $table) {
                $table->dropColumn('remind');
            });
        }
    }
};
