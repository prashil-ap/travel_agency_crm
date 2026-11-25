<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: manually entered flight bookings (no GDS / live booking).
 *
 * Amounts are stored in the transaction currency AND converted to the tenant base currency with
 * the rate used at the time, so later rate changes never alter history. Accounting posting is
 * added in Phase 14 (financially_posted_at); until then tickets remain editable.
 * ticket_events is the append-only history of every operation, including the supplier and
 * customer charges for cancellations, refunds, reissues and date changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('reference', 30);
            $table->string('pnr', 10)->nullable();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('booking_date');
            $table->string('type', 20)->default('flight');     // flight | dummy_ticket
            $table->string('trip_type', 20)->default('return'); // one_way | return | multi_city
            $table->string('status', 30)->default('draft');
            $table->foreignId('booked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'pnr']);
            $table->index(['tenant_id', 'status', 'booking_date']);
            $table->index(['tenant_id', 'customer_id']);
        });

        Schema::create('booking_passengers', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('traveller_id')->nullable()->constrained()->nullOnDelete();
            $table->string('passenger_type', 10)->default('adult'); // adult | child | infant
            $table->string('title', 10)->nullable();
            $table->string('first_name', 100);
            $table->string('last_name', 100);
            $table->date('date_of_birth')->nullable();
            $table->char('nationality', 2)->nullable();
            $table->text('passport_number')->nullable(); // encrypted
            $table->date('passport_expiry')->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'booking_id']);
            $table->index(['tenant_id', 'last_name']);
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->foreignId('passenger_id')->constrained('booking_passengers')->restrictOnDelete();
            $table->foreignId('airline_id')->constrained()->restrictOnDelete();
            $table->foreignId('original_ticket_id')->nullable()->constrained('tickets')->restrictOnDelete(); // reissue chain
            $table->string('ticket_number', 20);
            $table->date('issue_date');
            $table->string('travel_class', 20)->default('economy');
            $table->string('baggage_allowance', 60)->nullable();
            $table->string('fare_basis', 20)->nullable();
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 20, 8);
            $table->decimal('purchase_cost', 18, 3);
            $table->decimal('selling_price', 18, 3);
            $table->decimal('purchase_cost_base', 18, 3);
            $table->decimal('selling_price_base', 18, 3);
            $table->decimal('profit_base', 18, 3);
            $table->string('status', 20)->default('issued'); // issued | cancelled | refunded | reissued | void
            $table->timestamp('financially_posted_at')->nullable(); // set by accounting (Phase 14)
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'ticket_number']);
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'booking_id']);
            $table->index(['tenant_id', 'issue_date']);
        });

        Schema::create('ticket_segments', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->foreignId('airline_id')->constrained()->restrictOnDelete();
            $table->string('flight_number', 10);
            $table->foreignId('departure_airport_id')->constrained('airports')->restrictOnDelete();
            $table->foreignId('arrival_airport_id')->constrained('airports')->restrictOnDelete();
            $table->dateTime('departure_at'); // local time at departure airport
            $table->dateTime('arrival_at');   // local time at arrival airport
            $table->string('booking_class', 2)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'ticket_id', 'sequence']);
            $table->index(['tenant_id', 'departure_at']);
        });

        Schema::create('ticket_events', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 30); // issued | updated | cancelled | refunded | reissued | date_changed | voided
            $table->char('currency', 3)->nullable();
            $table->decimal('exchange_rate', 20, 8)->nullable();
            $table->decimal('supplier_charge', 18, 3)->default(0);  // paid / payable to supplier (penalty, fare difference)
            $table->decimal('customer_charge', 18, 3)->default(0);  // charged to customer
            $table->decimal('supplier_refund', 18, 3)->default(0);  // received / receivable from supplier
            $table->decimal('customer_refund', 18, 3)->default(0);  // paid / payable to customer
            $table->decimal('supplier_charge_base', 18, 3)->default(0);
            $table->decimal('customer_charge_base', 18, 3)->default(0);
            $table->decimal('supplier_refund_base', 18, 3)->default(0);
            $table->decimal('customer_refund_base', 18, 3)->default(0);
            $table->string('reason')->nullable();
            $table->json('details')->nullable(); // before/after values, segments, new ticket id...
            $table->timestamp('financially_posted_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'booking_id']);
            $table->index(['tenant_id', 'ticket_id']);
            $table->index(['tenant_id', 'type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_events');
        Schema::dropIfExists('ticket_segments');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('booking_passengers');
        Schema::dropIfExists('bookings');
    }
};
