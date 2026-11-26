<?php

namespace App\Domain\Staff;

use App\Domain\Staff\Models\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RoleProvisioner
{
    public function __construct(private TenantContext $context) {}

    /** Make the permissions table match the code catalogue (adds new, removes retired). Idempotent. */
    public function syncPermissions(): void
    {
        $names = PermissionRegistry::names();
        $existing = Permission::where('guard_name', 'web')->pluck('name')->all();

        foreach (array_diff($names, $existing) as $name) {
            Permission::create(['name' => $name, 'guard_name' => 'web']);
        }
        Permission::where('guard_name', 'web')->whereNotIn('name', $names)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Create any missing default roles for a tenant. Existing roles are never overwritten, so an
     * organisation's edits survive re-provisioning.
     */
    public function provision(Tenant $tenant): void
    {
        $this->syncPermissions();

        $this->context->run($tenant, function () use ($tenant) {
            DB::transaction(function () use ($tenant) {
                foreach (SystemRole::cases() as $system) {
                    $role = Role::firstOrCreate(
                        ['tenant_id' => $tenant->id, 'key' => $system->value],
                        ['name' => $system->englishLabel(), 'guard_name' => 'web', 'is_system' => true, 'description' => $system->description()],
                    );

                    // Offer each default permission exactly once (new roles get all; existing roles get
                    // only permissions introduced since). Removed permissions are never re-added.
                    $offered = DB::table('role_default_grants')->where('role_id', $role->id)->pluck('permission')->all();
                    $toOffer = array_values(array_diff($system->defaultPermissions(), $offered));

                    if ($toOffer) {
                        $role->givePermissionTo($toOffer);
                        DB::table('role_default_grants')->insertOrIgnore(array_map(
                            fn ($p) => ['role_id' => $role->id, 'permission' => $p, 'created_at' => now()], $toOffer,
                        ));
                    }
                }
            });
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function role(Tenant $tenant, SystemRole $system): Role
    {
        return Role::where('tenant_id', $tenant->id)->where('key', $system->value)->firstOrFail();
    }
}
