<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 13 – customer & supplier credit.
 *  - sales documents / receipts link to the journal entry that posted them, and record credit overrides;
 *  - supplier bills (credit purchases) with lines, supplier payments and their allocations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->foreignId('journal_entry_id')->nullable()->after('financially_posted_at')->constrained('journal_entries')->restrictOnDelete();
            $table->string('credit_override_reason')->nullable()->after('journal_entry_id');
            $table->foreignId('credit_override_by')->nullable()->after('credit_override_reason')->constrained('users')->nullOnDelete();
        });
        Schema::table('receipts', function (Blueprint $table) {
            $table->foreignId('journal_entry_id')->nullable()->after('financially_posted_at')->constrained('journal_entries')->restrictOnDelete();
        });

        Schema::create('supplier_bills', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('number', 30)->nullable(); // assigned when posted
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('supplier_reference', 60)->nullable(); // supplier's own invoice number
            $table->date('bill_date');
            $table->date('due_date');
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->decimal('subtotal', 18, 3)->default(0);
            $table->decimal('tax_total', 18, 3)->default(0);
            $table->decimal('total', 18, 3)->default(0);
            $table->decimal('total_base', 18, 3)->default(0);
            $table->string('status', 20)->default('draft'); // draft | posted | partially_paid | paid | void
            $table->text('notes')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'supplier_id', 'status']);
            $table->index(['tenant_id', 'due_date']);
        });

        Schema::create('supplier_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('supplier_bill_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete(); // cost / expense / asset debited
            $table->string('description', 500);
            $table->decimal('amount', 18, 3); // net
            $table->foreignId('tax_rate_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('tax_rate', 7, 4)->default(0);
            $table->decimal('tax_amount', 18, 3)->default(0);
            $table->decimal('line_total', 18, 3);
            $table->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('number', 30);
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->date('payment_date');
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete(); // cash / bank paid from
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->decimal('amount', 18, 3);
            $table->decimal('amount_base', 18, 3);
            $table->string('reference', 60)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('posted'); // posted | void
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'supplier_id', 'payment_date']);
        });

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('supplier_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_bill_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 3);
            $table->date('allocated_on');
            $table->timestamps();
            $table->index(['tenant_id', 'supplier_bill_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('supplier_bill_lines');
        Schema::dropIfExists('supplier_bills');
        Schema::table('receipts', fn (Blueprint $table) => $table->dropConstrainedForeignId('journal_entry_id'));
        Schema::table('sales_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('credit_override_by');
            $table->dropColumn('credit_override_reason');
            $table->dropConstrainedForeignId('journal_entry_id');
        });
    }
};
