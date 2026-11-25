<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: customers (individual + corporate), contacts, travellers, suppliers, plus two shared
 * foundations: per-tenant document numbering and private attachments.
 *
 * Balances are deliberately NOT stored here. Outstanding / available credit will be derived from
 * the accounting ledger (Phases 10-13), never from duplicated totals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('key', 40);            // customer, supplier, invoice, ...
            $table->string('prefix', 20)->default('');
            $table->unsignedTinyInteger('padding')->default(5);
            $table->unsignedBigInteger('next_number')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'key']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('code', 30);
            $table->string('type', 20); // individual | corporate
            $table->string('name');     // full name or company name
            $table->string('legal_name')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->char('nationality', 2)->nullable(); // individuals
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->char('country', 2)->nullable();
            $table->string('cr_number', 60)->nullable();  // commercial registration (corporate)
            $table->string('tax_number', 60)->nullable(); // VAT / tax registration
            $table->char('currency', 3)->default('OMR');
            // Credit profile foundation (limits are configuration; balances come from the ledger)
            $table->boolean('credit_enabled')->default(false);
            $table->decimal('credit_limit', 18, 3)->default(0);
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->string('credit_status', 20)->default('active'); // active | on_hold | blocked
            $table->string('credit_hold_reason')->nullable();
            $table->string('status', 20)->default('active'); // active | inactive
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'type', 'status']);
            $table->index(['tenant_id', 'name']);
            $table->index(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'email']);
        });

        Schema::create('customer_contacts', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('position')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('can_authorise_bookings')->default(false);
            $table->timestamps();
            $table->index(['tenant_id', 'customer_id']);
        });

        // People who travel. Individuals often book for family; corporates list authorised travellers.
        Schema::create('travellers', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('title', 10)->nullable();
            $table->string('first_name');
            $table->string('last_name');
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 10)->nullable();
            $table->char('nationality', 2)->nullable();
            $table->text('passport_number')->nullable(); // encrypted at rest
            $table->char('passport_country', 2)->nullable();
            $table->date('passport_expiry')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->boolean('is_authorised')->default(true); // corporate: authorised to travel on account
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'customer_id']);
            $table->index(['tenant_id', 'last_name', 'first_name']);
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('code', 30);
            $table->string('name');
            $table->string('type', 30); // airline | consolidator | hotel | visa | tour_operator | insurance | transport | other
            $table->string('contact_person')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->char('country', 2)->nullable();
            $table->string('tax_number', 60)->nullable();
            $table->char('currency', 3)->default('OMR');
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->boolean('credit_enabled')->default(false); // supplier extends credit to us
            $table->decimal('credit_limit', 18, 3)->default(0);
            $table->text('bank_details')->nullable(); // encrypted at rest
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'type', 'status']);
            $table->index(['tenant_id', 'name']);
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->morphs('attachable');
            $table->string('category', 40)->nullable(); // passport, visa, ticket, receipt, contract, other
            $table->string('disk', 40);
            $table->string('path', 512);
            $table->string('original_name');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'attachable_type', 'attachable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('travellers');
        Schema::dropIfExists('customer_contacts');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('number_sequences');
    }
};
