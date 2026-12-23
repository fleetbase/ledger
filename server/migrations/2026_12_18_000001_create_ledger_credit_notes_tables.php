<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit notes: a document issued against an invoice, whole or in part, that takes back what the
 * invoice charged. Kept in tables of their own so nothing that reads invoices (aging, the
 * dashboard, the overdue sweep, the public pay page, accounting sync) has to learn to leave them out.
 *
 * Also gives an invoice a subject: the record of another extension it bills (a Pallet sales order,
 * for one), which is not a Fleet-Ops order and so cannot live in `order_uuid`.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('ledger_credit_notes')) {
            Schema::create('ledger_credit_notes', function (Blueprint $table) {
                $table->id();
                $table->string('_key')->nullable();
                $table->uuid('uuid')->unique();
                $table->string('public_id', 191)->nullable()->unique();
                $table->char('company_uuid', 36)->index();
                $table->char('created_by_uuid', 36)->nullable();
                $table->char('invoice_uuid', 36)->index();
                $table->char('customer_uuid', 36)->nullable()->index();
                $table->string('customer_type')->nullable();
                $table->string('number', 191)->unique();
                $table->date('date')->nullable();
                $table->string('currency', 10)->nullable();
                // All amounts in the smallest currency unit.
                $table->bigInteger('subtotal')->default(0);
                $table->bigInteger('tax')->default(0);
                $table->bigInteger('total_amount')->default(0);
                // The part that took down what the invoice still asked for.
                $table->bigInteger('applied_amount')->default(0);
                // The part to give back because it was paid already, and how much of it went back.
                $table->bigInteger('refund_amount')->default(0);
                $table->bigInteger('refunded_amount')->default(0);
                // null (nothing to refund) | 'pending' | 'refunded' | 'failed'
                $table->string('refund_status', 30)->nullable();
                // 'gateway' | 'manual' | 'mixed'
                $table->string('refund_method', 30)->nullable();
                $table->string('status', 30)->default('issued')->index();
                $table->text('reason')->nullable();
                $table->text('notes')->nullable();
                // What it was issued for in another system, so the same event never issues it twice.
                $table->string('source_key', 191)->nullable()->unique();
                $table->json('meta')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('ledger_credit_note_items')) {
            Schema::create('ledger_credit_note_items', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->char('credit_note_uuid', 36)->index();
                $table->char('invoice_item_uuid', 36)->nullable()->index();
                $table->text('description')->nullable();
                $table->integer('quantity')->default(1);
                $table->bigInteger('unit_price')->default(0);
                // Signed: a fee kept back is a line below zero.
                $table->bigInteger('amount')->default(0);
                $table->decimal('tax_rate', 8, 2)->default(0);
                $table->bigInteger('tax_amount')->default(0);
                $table->json('meta')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('ledger_invoices') && !Schema::hasColumn('ledger_invoices', 'subject_uuid')) {
            Schema::table('ledger_invoices', function (Blueprint $table) {
                $table->string('subject_type', 100)->nullable()->after('order_uuid');
                $table->char('subject_uuid', 36)->nullable()->after('subject_type');
                $table->index(['subject_type', 'subject_uuid'], 'ledger_invoices_subject_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ledger_invoices') && Schema::hasColumn('ledger_invoices', 'subject_uuid')) {
            Schema::table('ledger_invoices', function (Blueprint $table) {
                $table->dropIndex('ledger_invoices_subject_index');
                $table->dropColumn(['subject_type', 'subject_uuid']);
            });
        }
        Schema::dropIfExists('ledger_credit_note_items');
        Schema::dropIfExists('ledger_credit_notes');
    }
};
