<?php

namespace App\Domain\Staff;

use App\Domain\Modules\ModuleAccess;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Level 3 of access control. A catalogue permission is granted only when ALL hold:
 *   1. a tenant context is set and the user is an active member of that tenant;
 *   2. the permission's module is enabled for the tenant (levels 1 + 2);
 *   3. one of the user's roles in THIS tenant grants it.
 * Registered as a Gate::before hook, so $user->can('customers.create') and Filament/Blade
 * checks all go through here. Platform roles never satisfy tenant permissions.
 */
class TenantPermissions
{
    /** @var array<int, int> user id => tenant id whose roles are currently loaded on the model */
    private array $loadedFor = [];

    public function __construct(private TenantContext $context, private ModuleAccess $modules) {}

    public function allows(User $user, string $permission): bool
    {
        $tenant = $this->context->get();

        if (! $tenant || ! $user->is_active || ! PermissionRegistry::exists($permission)) {
            return false;
        }

        $module = PermissionRegistry::moduleOf($permission);
        if ($module && ! $this->modules->enabled($module, $tenant)) {
            return false;
        }

        if (! $user->canAccessTenant($tenant)) {
            return false;
        }

        $this->ensureRolesLoadedFor($user, $tenant->id);

        try {
            return $user->hasPermissionTo($permission);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    /** All catalogue permissions the user effectively has in the current tenant. @return list<string> */
    public function effective(User $user): array
    {
        return array_values(array_filter(PermissionRegistry::names(), fn ($p) => $this->allows($user, $p)));
    }

    /** Raw role grants in the current tenant, ignoring module state (for escalation checks). @return list<string> */
    public function granted(User $user): array
    {
        $tenant = $this->context->getOrFail();
        $this->ensureRolesLoadedFor($user, $tenant->id);

        return $user->getAllPermissions()->pluck('name')->all();
    }

    public function forget(User $user): void
    {
        unset($this->loadedFor[$user->id]);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    /** Spatie caches roles on the model; reload them whenever the tenant changes. */
    private function ensureRolesLoadedFor(User $user, int $tenantId): void
    {
        if (($this->loadedFor[$user->id] ?? null) !== $tenantId) {
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $this->loadedFor[$user->id] = $tenantId;
        }

        // Eager load (strict mode forbids lazy loading); spatie applies the team filter itself.
        $user->loadMissing(['roles.permissions', 'permissions']);
    }
}
