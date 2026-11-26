<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reporting performance (measured on 80,000 ledger lines / 25,000 invoices):
 *  - journal_lines: period reports (P&L, trial balance, daily/monthly) filter by DATE then group by
 *    account. The existing (tenant, account, date) index cannot range-scan dates, so this covering
 *    index (tenant, date, account, debit, credit) lets MySQL read only the period, from the index.
 *  - document_allocations: per-invoice "paid so far" sums now run as correlated subqueries; the
 *    allocatable side (credit notes / receipts applied) gets a tenant-free composite for that lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->index(['tenant_id', 'entry_date', 'account_id', 'debit', 'credit'], 'journal_lines_period_report');
        });
        Schema::table('document_allocations', function (Blueprint $table) {
            $table->index(['sales_document_id', 'amount'], 'document_allocations_doc_amount');
            $table->index(['allocatable_type', 'allocatable_id', 'amount'], 'document_allocations_source_amount');
        });
    }

    public function down(): void
    {
        Schema::table('journal_lines', fn (Blueprint $table) => $table->dropIndex('journal_lines_period_report'));
        Schema::table('document_allocations', function (Blueprint $table) {
            $table->dropIndex('document_allocations_doc_amount');
            $table->dropIndex('document_allocations_source_amount');
        });
    }
};
