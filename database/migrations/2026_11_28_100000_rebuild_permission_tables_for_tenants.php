<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4: permissions become tenant-scoped (spatie "teams" keyed by tenant_id).
 * The Phase 0 permission tables were created without teams and hold no data, so they are
 * rebuilt with the package's own migration now that config('permission.teams') is true.
 */
return new class extends Migration
{
    private function packageMigration(): Migration
    {
        return require database_path('migrations/2026_11_25_110259_create_permission_tables.php');
    }

    public function up(): void
    {
        $this->packageMigration()->down();
        $this->packageMigration()->up();

        Schema::table('roles', function (Blueprint $table) {
            // System roles carry a stable key (organisation_admin, accountant, ...); custom roles have none.
            $table->string('key', 40)->nullable()->after('name');
            $table->boolean('is_system')->default(false)->after('key');
            $table->string('description')->nullable()->after('is_system');
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
            $table->unique(['tenant_id', 'key']);
        });

        Schema::table('model_has_roles', function (Blueprint $table) {
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
        });
        Schema::table('model_has_permissions', function (Blueprint $table) {
            $table->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('model_has_permissions', fn (Blueprint $t) => $t->dropForeign(['tenant_id']));
        Schema::table('model_has_roles', fn (Blueprint $t) => $t->dropForeign(['tenant_id']));
        Schema::table('roles', function (Blueprint $table) {
            $table->dropForeign(['tenant_id']);
            $table->dropUnique(['tenant_id', 'key']);
            $table->dropColumn(['key', 'is_system', 'description']);
        });
        $this->packageMigration()->down();
    }
};
