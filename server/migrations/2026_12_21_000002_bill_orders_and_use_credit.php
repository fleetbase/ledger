<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * An invoice can bill several orders: each line says which order it is for. A customer's kept credit
 * can pay for a later invoice: each use says which credit note it came from. And an invoice says
 * when its customer was last reminded of it.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('ledger_invoice_items', 'order_uuid')) {
            Schema::table('ledger_invoice_items', function (Blueprint $table) {
                $table->char('order_uuid', 36)->nullable()->index();
            });
        }

        if (!Schema::hasColumn('ledger_invoices', 'reminded_at')) {
            Schema::table('ledger_invoices', function (Blueprint $table) {
                $table->timestamp('reminded_at')->nullable();
            });
        }

        if (!Schema::hasTable('ledger_credit_applications')) {
            Schema::create('ledger_credit_applications', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->char('company_uuid', 36)->index();
                $table->char('credit_note_uuid', 36)->index();
                $table->char('invoice_uuid', 36)->index();
                $table->char('created_by_uuid', 36)->nullable();
                $table->bigInteger('amount');
                $table->softDeletes();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_credit_applications');
        if (Schema::hasColumn('ledger_invoices', 'reminded_at')) {
            Schema::table('ledger_invoices', function (Blueprint $table) {
                $table->dropColumn('reminded_at');
            });
        }
        if (Schema::hasColumn('ledger_invoice_items', 'order_uuid')) {
            Schema::table('ledger_invoice_items', function (Blueprint $table) {
                $table->dropIndex(['order_uuid']);
                $table->dropColumn('order_uuid');
            });
        }
    }
};
