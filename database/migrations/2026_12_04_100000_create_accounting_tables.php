<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 10: double-entry accounting foundation.
 *
 * accounts           chart of accounts; group accounts form the hierarchy and cannot be posted to.
 * fiscal_years       financial years; accounting_periods are their (monthly) periods with
 *                    open / locked / closed status. Posting needs an open period.
 * journal_entries    one voucher per business event; immutable once posted. idempotency_key makes
 *                    automatic posting safe to retry (same key => same entry, never a duplicate).
 * journal_lines      debit/credit lines in BASE currency (+ optional foreign amount), optionally
 *                    tagged with a party (customer/supplier) to drive sub-ledgers.
 * account_mappings   configurable "which account does X post to" (receivables, ticket sales, ...).
 *
 * All monetary columns are DECIMAL(18,3); no balances are stored: every ledger and report is
 * derived from journal_lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('parent_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->string('type', 20);                 // asset | liability | equity | income | expense
            $table->string('subtype', 30)->nullable();  // cash | bank | receivable | payable | tax_input | tax_output | customer_advance | supplier_advance | cost_of_sales ...
            $table->boolean('is_group')->default(false);
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->char('currency', 3)->nullable();    // bank/cash accounts held in a foreign currency
            $table->string('description')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'type']);
            $table->index(['tenant_id', 'subtype']);
        });

        Schema::create('fiscal_years', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('name', 30);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 10)->default('open'); // open | closed
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'start_date', 'end_date']);
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('fiscal_year_id')->constrained()->cascadeOnDelete();
            $table->string('name', 30);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 10)->default('open'); // open | locked | closed
            $table->timestamp('locked_at')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'start_date', 'end_date']);
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('number', 30);
            $table->date('entry_date');
            $table->foreignId('accounting_period_id')->constrained()->restrictOnDelete();
            $table->string('voucher_type', 20); // sales | purchase | payment | receipt | contra | journal | expense | credit_note | debit_note | reversal | opening | closing
            $table->string('narration', 500);
            $table->nullableMorphs('source');   // the business document that produced the entry
            $table->string('idempotency_key', 120)->nullable();
            $table->decimal('total', 18, 3);    // sum of debits (= sum of credits)
            $table->foreignId('reversal_of_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversed_by_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'entry_date']);
            $table->index(['tenant_id', 'voucher_type', 'entry_date']);
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('journal_entry_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->decimal('debit', 18, 3)->default(0);
            $table->decimal('credit', 18, 3)->default(0);
            $table->char('currency', 3)->nullable();           // transaction currency (if not base)
            $table->decimal('foreign_amount', 18, 3)->nullable();
            $table->decimal('exchange_rate', 20, 8)->nullable();
            $table->nullableMorphs('party');                   // Customer | Supplier (sub-ledgers)
            $table->string('description', 500)->nullable();
            $table->date('entry_date');                         // denormalised for fast ledger queries
            $table->timestamps();
            $table->index(['tenant_id', 'account_id', 'entry_date']);
            $table->index(['tenant_id', 'party_type', 'party_id', 'entry_date']);
        });

        Schema::create('account_mappings', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('key', 60);
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });
    }

    public function down(): void
    {
        foreach (['account_mappings', 'journal_lines', 'journal_entries', 'accounting_periods', 'fiscal_years', 'accounts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
