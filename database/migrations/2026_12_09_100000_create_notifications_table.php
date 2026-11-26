<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 17 – in-app notifications (Laravel database notifications, shown in Filament's bell).
 * tenant_id keeps a user's notifications per organisation; dedupe_key prevents repeats.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('dedupe_key', 150)->nullable();
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'tenant_id', 'read_at'], 'notifications_inbox');
            $table->unique(['notifiable_type', 'notifiable_id', 'tenant_id', 'dedupe_key'], 'notifications_dedupe');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
