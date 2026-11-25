<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 master data.
 *  - airlines / airports: shared platform catalogue (tenant_id NULL) + tenant-specific custom
 *    records (tenant_id set). Tenants see global + their own, never another tenant's.
 *  - master_data_usage: per-tenant selection counts so autocomplete ranks frequent choices first.
 *  - service_categories: tenant-owned list of sellable services.
 *  - currencies: global ISO list with minor units (OMR = 3 decimals).
 *  - exchange_rates: tenant-owned, dated, manual rates to the tenant's base currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('airlines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete(); // NULL = platform catalogue
            $table->string('name');
            $table->char('iata_code', 2)->nullable();
            $table->char('icao_code', 3)->nullable();
            $table->char('country', 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['iata_code']);
            $table->index(['tenant_id', 'is_active']);
            $table->index(['name']);
        });

        Schema::create('airports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->char('iata_code', 3)->nullable();
            $table->char('icao_code', 4)->nullable();
            $table->string('city', 120);
            $table->char('country', 2);
            $table->string('timezone', 64);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['iata_code']);
            $table->index(['tenant_id', 'is_active']);
            $table->index(['city']);
            $table->index(['name']);
        });

        Schema::create('master_data_usage', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('type', 30); // airline | airport
            $table->unsignedBigInteger('record_id');
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->unique(['tenant_id', 'type', 'record_id']);
            $table->index(['tenant_id', 'type', 'uses']);
        });

        Schema::create('service_categories', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('code', 40);
            $table->string('name');
            $table->string('module', 40)->nullable(); // module this service belongs to (hidden when disabled)
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });

        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->string('name');
            $table->string('symbol', 10)->nullable();
            $table->unsignedTinyInteger('decimal_places')->default(2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->char('currency', 3);       // foreign currency
            $table->char('base_currency', 3);  // tenant base at time of entry
            $table->decimal('rate', 20, 8);    // 1 unit of currency = rate units of base
            $table->date('effective_date');
            $table->string('source', 30)->default('manual');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->foreign('currency')->references('code')->on('currencies');
            $table->foreign('base_currency')->references('code')->on('currencies');
            $table->unique(['tenant_id', 'currency', 'base_currency', 'effective_date'], 'exchange_rates_unique_per_day');
            $table->index(['tenant_id', 'currency', 'effective_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('currencies');
        Schema::dropIfExists('service_categories');
        Schema::dropIfExists('master_data_usage');
        Schema::dropIfExists('airports');
        Schema::dropIfExists('airlines');
    }
};
