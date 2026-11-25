<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8: optional travel modules (hotels, visas, tours, holidays, insurance, transport).
 *
 * One shared core (service_bookings + service_booking_events) holds what billing and accounting
 * need from every module: customer, supplier, amounts in transaction + base currency, status and
 * an append-only history of charges/refunds. Each module keeps its specific fields in a typed
 * detail table. Modules stay independently switchable; their data is never removed when disabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_bookings', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('module', 30); // hotels | visas | tours | holidays | insurance | transport
            $table->string('reference', 30);
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete(); // optional link to a flight booking
            $table->string('status', 20)->default('pending'); // pending | confirmed | completed | cancelled | refunded
            $table->string('supplier_reference', 60)->nullable();
            $table->date('service_date');           // check-in / travel / start date
            $table->date('end_date')->nullable();   // check-out / return / expiry
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('purchase_cost', 18, 3);
            $table->decimal('selling_price', 18, 3);
            $table->decimal('purchase_cost_base', 18, 3);
            $table->decimal('selling_price_base', 18, 3);
            $table->decimal('profit_base', 18, 3);
            $table->timestamp('financially_posted_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'module', 'status']);
            $table->index(['tenant_id', 'module', 'service_date']);
            $table->index(['tenant_id', 'customer_id']);
        });

        Schema::create('service_booking_guests', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('traveller_id')->nullable()->constrained()->nullOnDelete();
            $table->string('full_name');
            $table->string('guest_type', 10)->default('adult');
            $table->timestamps();
            $table->index(['tenant_id', 'service_booking_id']);
        });

        Schema::create('service_booking_events', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->constrained()->restrictOnDelete();
            $table->string('type', 30); // created | updated | status_changed | cancelled | refunded | amended
            $table->char('currency', 3)->nullable();
            $table->decimal('exchange_rate', 20, 8)->nullable();
            foreach (['supplier_charge', 'customer_charge', 'supplier_refund', 'customer_refund'] as $c) {
                $table->decimal($c, 18, 3)->default(0);
                $table->decimal("{$c}_base", 18, 3)->default(0);
            }
            $table->string('reason')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('financially_posted_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'service_booking_id']);
            $table->index(['tenant_id', 'type', 'created_at']);
        });

        // ---- Module detail tables (one row per service booking) ----

        Schema::create('hotel_stays', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('hotel_name');
            $table->string('city', 120);
            $table->char('country', 2)->nullable();
            $table->unsignedSmallInteger('rooms')->default(1);
            $table->string('room_type', 100)->nullable();
            $table->string('board_basis', 10)->nullable(); // RO | BB | HB | FB | AI
            $table->unsignedSmallInteger('adults')->default(1);
            $table->unsignedSmallInteger('children')->default(0);
            $table->string('confirmation_number', 60)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'city']);
        });

        Schema::create('visa_applications', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('traveller_id')->nullable()->constrained()->nullOnDelete();
            $table->string('applicant_name');
            $table->char('applicant_nationality', 2)->nullable();
            $table->text('passport_number')->nullable(); // encrypted
            $table->char('destination_country', 2);
            $table->string('visa_type', 60);              // tourist, business, transit, work, umrah...
            $table->string('entry_type', 10)->default('single'); // single | multiple
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->date('application_date');
            $table->string('application_status', 20)->default('draft'); // draft | submitted | in_process | approved | rejected | collected
            $table->string('government_reference', 60)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_until')->nullable();
            $table->json('required_documents')->nullable(); // [{name, received:bool}]
            $table->timestamps();
            $table->index(['tenant_id', 'application_status']);
            $table->index(['tenant_id', 'valid_until']);
        });

        Schema::create('package_bookings', function (Blueprint $table) { // tours and holidays
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('package_name');
            $table->string('destination');
            $table->char('country', 2)->nullable();
            $table->unsignedSmallInteger('adults')->default(1);
            $table->unsignedSmallInteger('children')->default(0);
            $table->text('inclusions')->nullable();
            $table->text('itinerary')->nullable();
            $table->timestamps();
        });

        Schema::create('insurance_policies', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('policy_number', 60)->nullable();
            $table->string('plan_name');
            $table->string('coverage_area', 60)->nullable(); // GCC, Worldwide excl. USA...
            $table->unsignedSmallInteger('insured_count')->default(1);
            $table->timestamps();
            $table->index(['tenant_id', 'policy_number']);
        });

        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('service_booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('pickup_location');
            $table->string('dropoff_location');
            $table->dateTime('pickup_at');
            $table->string('vehicle_type', 60)->nullable();
            $table->unsignedSmallInteger('passengers')->default(1);
            $table->string('driver_details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['transfers', 'insurance_policies', 'package_bookings', 'visa_applications', 'hotel_stays', 'service_booking_events', 'service_booking_guests', 'service_bookings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
