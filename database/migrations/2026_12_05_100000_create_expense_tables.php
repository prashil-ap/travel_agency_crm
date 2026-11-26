<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12: expense management.
 *
 * Expenses move draft -> pending_verification -> approved (posted) | rejected, and approved ones
 * can be voided (reversal entry). Amounts are kept in transaction and base currency with the
 * rate used. Posting is done by the central PostingService; journal links are stored here.
 * Recurring schedules only ever create DRAFT expenses for review (never silent posting).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('parent_id')->nullable()->constrained('expense_categories')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name');
            $table->foreignId('account_id')->nullable()->constrained('accounts')->restrictOnDelete(); // ledger account it posts to
            $table->boolean('is_group')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('name');
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('paid_to')->nullable();
            $table->string('description')->nullable();
            $table->char('currency', 3);
            $table->decimal('amount', 18, 3);
            $table->foreignId('tax_rate_id')->nullable()->constrained()->nullOnDelete();
            $table->string('payment_method', 20)->default('bank');
            $table->foreignId('paid_from_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('frequency', 20); // weekly | monthly | quarterly | yearly
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_run_date');
            $table->date('last_generated_for')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'is_active', 'next_run_date']);
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('number', 30)->nullable(); // assigned on submission
            $table->date('expense_date');
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->string('description', 500);
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('paid_to')->nullable();
            $table->string('reference', 60)->nullable(); // bill / receipt number
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->decimal('amount', 18, 3);          // net
            $table->foreignId('tax_rate_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('tax_rate', 7, 4)->default(0);
            $table->decimal('tax_amount', 18, 3)->default(0);
            $table->decimal('total', 18, 3);
            $table->decimal('total_base', 18, 3);
            $table->string('payment_method', 20);      // cash | bank | card | credit | partial
            $table->foreignId('paid_from_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->decimal('paid_at_entry', 18, 3)->default(0); // amount paid when the expense was recorded
            $table->string('payment_status', 20)->default('unpaid'); // unpaid | partially_paid | paid
            $table->string('status', 30)->default('draft'); // draft | pending_verification | approved | rejected | void
            $table->foreignId('recurring_expense_id')->nullable()->constrained()->nullOnDelete();
            $table->date('recurring_period')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'recurring_expense_id', 'recurring_period'], 'expenses_recurring_once');
            $table->index(['tenant_id', 'status', 'expense_date']);
            $table->index(['tenant_id', 'expense_category_id', 'expense_date']);
            $table->index(['tenant_id', 'payment_status']);
        });

        Schema::create('expense_payments', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('expense_id')->constrained()->restrictOnDelete();
            $table->date('payment_date');
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete(); // cash / bank paid from
            $table->decimal('amount', 18, 3);
            $table->string('reference', 60)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'expense_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_payments');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('recurring_expenses');
        Schema::dropIfExists('expense_categories');
    }
};
