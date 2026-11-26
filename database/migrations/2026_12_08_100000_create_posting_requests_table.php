<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 15 – accountant verification. A posting request holds a proposed journal entry (or a
 * review-only item such as a credit override) until someone other than its creator approves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posting_requests', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('category', 40);              // invoice, receipt, supplier_bill, journal, credit_override...
            $table->string('voucher_type', 20)->nullable(); // null = review only, nothing to post
            $table->date('entry_date')->nullable();
            $table->string('narration', 500);
            $table->json('lines')->nullable();            // [{account_id, debit, credit, description, party_type, party_id}]
            $table->decimal('amount_base', 18, 3)->default(0);
            $table->nullableMorphs('source');
            $table->string('idempotency_key', 120)->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('rejection_reason')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_requests');
    }
};
