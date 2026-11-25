<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Level 1: modules included in a plan (core modules are implicit and never stored).
        Schema::create('plan_modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->string('module', 40);
            $table->timestamps();
            $table->unique(['plan_id', 'module']);
        });

        // Level 2: organisation's own on/off choice. No row = enabled by default when entitled.
        Schema::create('tenant_modules', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->string('module', 40);
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('changed_at')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'module']);
        });

        // Tenant-side audit trail (used by every tenant module from here on).
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->tenant();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 80);
            $table->nullableMorphs('subject');
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('meta')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'action']);
        });

        // Replace the Phase 2 accounting/report flags with real module entitlements.
        $now = now();
        foreach (DB::table('plans')->get(['id', 'allows_accounting', 'allows_advanced_reports']) as $plan) {
            $rows = [];
            if ($plan->allows_accounting) {
                $rows[] = 'accounting';
            }
            if ($plan->allows_advanced_reports) {
                $rows[] = 'advanced_reports';
                $rows[] = 'accounting';
            }
            foreach (array_unique($rows) as $module) {
                DB::table('plan_modules')->insert(['plan_id' => $plan->id, 'module' => $module, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['allows_accounting', 'allows_advanced_reports']);
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('allows_advanced_reports')->default(false);
            $table->boolean('allows_accounting')->default(false);
        });
        DB::table('plans')->whereIn('id', DB::table('plan_modules')->where('module', 'accounting')->pluck('plan_id'))->update(['allows_accounting' => true]);
        DB::table('plans')->whereIn('id', DB::table('plan_modules')->where('module', 'advanced_reports')->pluck('plan_id'))->update(['allows_advanced_reports' => true]);

        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('tenant_modules');
        Schema::dropIfExists('plan_modules');
    }
};
