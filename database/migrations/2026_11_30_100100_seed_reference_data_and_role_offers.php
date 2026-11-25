<?php

use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Permissions introduced in Phase 6; existing system roles have not been offered them yet. */
    private const NEW_IN_PHASE_6 = ['settings.master_data', 'settings.exchange_rates'];

    public function up(): void
    {
        // Platform reference data (idempotent; safe to re-run via db:seed --class=ReferenceDataSeeder).
        (new ReferenceDataSeeder)->run();

        /*
         * Which default permissions have already been offered to each system role. New catalogue
         * permissions are granted to system roles once; if an organisation later removes one, it is
         * never re-added. This lets new features reach existing tenants without overwriting edits.
         */
        Schema::create('role_default_grants', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('permission', 125);
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['role_id', 'permission']);
        });

        // Backfill: everything a system role currently has counts as already offered.
        $rows = DB::table('roles')
            ->join('role_has_permissions', 'role_has_permissions.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('roles.is_system', true)
            ->whereNotIn('permissions.name', self::NEW_IN_PHASE_6)
            ->get(['roles.id as role_id', 'permissions.name as permission']);

        foreach ($rows->chunk(500) as $chunk) {
            DB::table('role_default_grants')->insertOrIgnore($chunk->map(fn ($r) => (array) $r)->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('role_default_grants');
    }
};
