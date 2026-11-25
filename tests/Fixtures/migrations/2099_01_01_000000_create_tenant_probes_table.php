<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Test-only table used to verify the tenancy layer independently of business modules. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_probes', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('code', 20);
            $table->string('name');
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_probes');
    }
};
