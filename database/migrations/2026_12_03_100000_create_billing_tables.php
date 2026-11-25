<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9: invoicing and billing.
 *
 * sales_documents holds quotations, invoices, credit notes and debit notes (one engine, one line
 * structure). Once issued, a document is immutable: corrections are made with credit/debit notes
 * or a void (unpaid only). The customer details are snapshotted at issue time so reprints show
 * the original values. Receipts are allocated to invoices/debit notes (partial and split
 * payments); credit notes are allocated the same way. Balances are derived from allocations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('name', 60);
            $table->string('code', 20);
            $table->decimal('rate', 7, 4); // percent, e.g. 5.0000
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('sales_documents', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('type', 20); // quotation | invoice | credit_note | debit_note
            $table->string('number', 30)->nullable(); // assigned on issue (drafts have none)
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('related_document_id')->nullable()->constrained('sales_documents')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('issue_date');
            $table->date('due_date')->nullable();     // invoices / debit notes
            $table->date('valid_until')->nullable();  // quotations
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->decimal('subtotal', 18, 3)->default(0);       // before discount
            $table->decimal('discount_total', 18, 3)->default(0);
            $table->decimal('tax_total', 18, 3)->default(0);
            $table->decimal('total', 18, 3)->default(0);
            $table->decimal('total_base', 18, 3)->default(0);
            $table->decimal('tax_total_base', 18, 3)->default(0);
            $table->string('customer_reference', 60)->nullable(); // customer's PO / reference
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->json('customer_snapshot')->nullable(); // name, code, address, tax/CR numbers at issue time
            $table->json('seller_snapshot')->nullable();   // agency legal name, VAT no, address at issue time
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamp('financially_posted_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'type', 'number']);
            $table->index(['tenant_id', 'type', 'status']);
            $table->index(['tenant_id', 'customer_id', 'issue_date']);
            $table->index(['tenant_id', 'due_date']);
        });

        Schema::create('sales_document_lines', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('sales_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('service_category_id')->nullable()->constrained()->nullOnDelete();
            $table->nullableMorphs('source'); // Ticket, ServiceBooking, TicketEvent, ServiceBookingEvent
            $table->string('description', 500);
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 18, 3);
            $table->decimal('discount_amount', 18, 3)->default(0);
            $table->foreignId('tax_rate_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('tax_rate', 7, 4)->default(0); // snapshot
            $table->decimal('line_subtotal', 18, 3);        // qty * price - discount
            $table->decimal('tax_amount', 18, 3)->default(0);
            $table->decimal('line_total', 18, 3);
            $table->timestamps();
            $table->index(['tenant_id', 'sales_document_id']);
            $table->index(['tenant_id', 'source_type', 'source_id']);
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('number', 30);
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('receipt_date');
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->decimal('amount', 18, 3);
            $table->decimal('amount_base', 18, 3);
            $table->string('method', 20); // cash | bank_transfer | card | cheque | online
            $table->string('reference', 60)->nullable(); // cheque no, transfer ref, card auth...
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('issued'); // issued | void
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->timestamp('financially_posted_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'customer_id', 'receipt_date']);
        });

        // Receipts and credit notes settle invoices / debit notes.
        Schema::create('document_allocations', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->morphs('allocatable'); // Receipt | SalesDocument (credit note)
            $table->foreignId('sales_document_id')->constrained()->restrictOnDelete(); // invoice or debit note
            $table->decimal('amount', 18, 3);
            $table->date('allocated_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'sales_document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_allocations');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('sales_document_lines');
        Schema::dropIfExists('sales_documents');
        Schema::dropIfExists('tax_rates');
    }
};
