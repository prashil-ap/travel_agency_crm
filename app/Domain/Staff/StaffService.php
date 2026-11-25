<?php

namespace App\Domain\Staff;

use App\Domain\Audit\AuditLogger;
use App\Domain\Platform\Services\TenantAdministration;
use App\Domain\Platform\Services\UsageLimiter;
use App\Domain\Staff\Exceptions\StaffChangeNotAllowed;
use App\Domain\Staff\Models\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * All staff / role changes inside a tenant. Guards:
 *  - plan user limit and custom-role entitlement;
 *  - no privilege escalation: an actor can only grant permissions they hold themselves;
 *  - no lockout: at least one active member must keep staff.manage + roles.manage;
 *  - users cannot deactivate themselves;
 *  - every change is audited.
 */
class StaffService
{
    private const ADMIN_PERMISSIONS = ['staff.manage', 'roles.manage'];

    public function __construct(
        private TenantContext $context,
        private TenantAdministration $tenants,
        private UsageLimiter $usage,
        private TenantPermissions $permissions,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<int>  $roleIds
     */
    public function addStaff(User $actor, string $name, string $email, ?string $password, array $roleIds): User
    {
        $tenant = $this->context->getOrFail();
        $roles = $this->rolesForTenant($roleIds);
        $this->assertCanGrant($actor, $roles);

        return DB::transaction(function () use ($tenant, $name, $email, $password, $roles) {
            $user = User::firstOrNew(['email' => Str::lower(trim($email))]);
            if (! $user->exists) {
                $user->fill(['name' => $name, 'password' => $password ?: Str::password(32)])->save();
            }

            $membership = $tenant->users()->whereKey($user->id)->first()?->pivot;
            if ($membership?->is_active) {
                throw new StaffChangeNotAllowed("{$user->email} is already a member of this organisation.");
            }

            $this->tenants->addMember($tenant, $user); // enforces plan user limit under a tenant lock
            $user->syncRoles($roles);
            $this->flush($user);

            $this->audit->log('staff.added', $user, null, ['roles' => $roles->pluck('name')->all()], ['email' => $user->email]);

            return $user;
        });
    }

    /** @param list<int> $roleIds */
    public function setRoles(User $actor, User $member, array $roleIds): void
    {
        $this->assertMember($member);
        $roles = $this->rolesForTenant($roleIds);
        $before = $member->roles()->pluck('name')->all();

        // Removing a role the actor could not grant is also an escalation vector (e.g. demoting an admin).
        $this->assertCanGrant($actor, $roles->merge($member->roles()->get()));

        DB::transaction(function () use ($member, $roles, $before) {
            $member->syncRoles($roles);
            $this->flush($member);
            $this->assertNoLockout();

            $this->audit->log('staff.roles_changed', $member, ['roles' => $before], ['roles' => $roles->pluck('name')->all()]);
        });
    }

    public function deactivate(User $actor, User $member): void
    {
        $this->assertMember($member);
        if ($actor->is($member)) {
            throw new StaffChangeNotAllowed('You cannot deactivate your own account.');
        }
        $this->assertCanGrant($actor, $member->roles()->get());

        DB::transaction(function () use ($member) {
            $this->context->getOrFail()->users()->updateExistingPivot($member->id, ['is_active' => false]);
            $this->flush($member);
            $this->assertNoLockout();
            $this->audit->log('staff.deactivated', $member, ['is_active' => true], ['is_active' => false]);
        });
    }

    public function reactivate(User $actor, User $member): void
    {
        $tenant = $this->context->getOrFail();
        $pivot = $tenant->users()->whereKey($member->id)->first()?->pivot ?? throw new StaffChangeNotAllowed('Not a member of this organisation.');
        if ($pivot->is_active) {
            return;
        }
        $this->assertCanGrant($actor, $member->roles()->get());

        DB::transaction(function () use ($tenant, $member) {
            Tenant::whereKey($tenant->id)->lockForUpdate()->first();
            $this->usage->assertCanAddUser($tenant);
            $tenant->users()->updateExistingPivot($member->id, ['is_active' => true]);
            $this->audit->log('staff.reactivated', $member, ['is_active' => false], ['is_active' => true]);
        });
    }

    /** @param list<string> $permissions */
    public function createRole(User $actor, string $name, ?string $description, array $permissions): Role
    {
        $tenant = $this->context->getOrFail();
        if (! $tenant->currentSubscription?->plan?->allows_custom_roles) {
            throw new StaffChangeNotAllowed('Your subscription plan does not include custom roles.');
        }
        $permissions = $this->validPermissions($permissions);
        $this->assertCanGrantPermissions($actor, $permissions);

        return DB::transaction(function () use ($tenant, $name, $description, $permissions) {
            if (Role::where('tenant_id', $tenant->id)->where('name', $name)->exists()) {
                throw new StaffChangeNotAllowed("A role named {$name} already exists.");
            }
            $role = Role::create(['name' => $name, 'guard_name' => 'web', 'description' => $description, 'tenant_id' => $tenant->id]);
            $role->syncPermissions($permissions);
            $this->flushAll();
            $this->audit->log('role.created', $role, null, ['name' => $name, 'permissions' => $permissions]);

            return $role;
        });
    }

    /** @param list<string> $permissions */
    public function updateRole(User $actor, Role $role, ?string $name, ?string $description, array $permissions): void
    {
        $this->assertRoleInTenant($role);
        $permissions = $this->validPermissions($permissions);
        $before = $role->permissions()->pluck('name')->all();

        // Actor must hold every permission being added AND removed.
        $this->assertCanGrantPermissions($actor, array_unique([...array_diff($permissions, $before), ...array_diff($before, $permissions)]));

        DB::transaction(function () use ($role, $name, $description, $permissions, $before) {
            $changes = ['description' => $description];
            if (! $role->is_system && $name) {
                $changes['name'] = $name; // system role names stay stable
            }
            $role->update($changes);
            $role->syncPermissions($permissions);
            $this->flushAll();
            $this->assertNoLockout();

            $this->audit->log('role.updated', $role,
                ['permissions' => $before],
                ['permissions' => $permissions],
                ['added' => array_values(array_diff($permissions, $before)), 'removed' => array_values(array_diff($before, $permissions))],
            );
        });
    }

    public function deleteRole(User $actor, Role $role): void
    {
        $this->assertRoleInTenant($role);
        if ($role->is_system) {
            throw new StaffChangeNotAllowed('Default roles cannot be deleted.');
        }
        if (DB::table('model_has_roles')->where('role_id', $role->id)->exists()) {
            throw new StaffChangeNotAllowed('Remove this role from all staff before deleting it.');
        }
        $this->assertCanGrantPermissions($actor, $role->permissions()->pluck('name')->all());

        DB::transaction(function () use ($role) {
            $this->audit->log('role.deleted', $role, ['name' => $role->name, 'permissions' => $role->permissions()->pluck('name')->all()]);
            $role->delete();
            $this->flushAll();
        });
    }

    // ---------------------------------------------------------------- guards

    /** @param \Illuminate\Support\Collection<int, Role> $roles */
    private function assertCanGrant(User $actor, $roles): void
    {
        $this->assertCanGrantPermissions($actor, $roles->flatMap(fn (Role $r) => $r->permissions->pluck('name'))->unique()->all());
    }

    /** @param list<string> $permissions */
    private function assertCanGrantPermissions(User $actor, array $permissions): void
    {
        $missing = array_diff($permissions, $this->permissions->granted($actor));
        if ($missing) {
            throw new StaffChangeNotAllowed('You cannot grant or remove permissions you do not have yourself ('.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ', ...' : '').').');
        }
    }

    private function assertNoLockout(): void
    {
        $tenant = $this->context->getOrFail();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $admins = $tenant->users()->wherePivot('is_active', true)->where('users.is_active', true)->get()
            ->filter(function (User $u) {
                $this->permissions->forget($u);
                $granted = $this->permissions->granted($u);

                return ! array_diff(self::ADMIN_PERMISSIONS, $granted);
            });

        if ($admins->isEmpty()) {
            throw new StaffChangeNotAllowed('This change would leave no active staff able to manage staff and roles.');
        }
    }

    private function assertMember(User $member): void
    {
        if (! $this->context->getOrFail()->users()->whereKey($member->id)->exists()) {
            throw new StaffChangeNotAllowed('Not a member of this organisation.');
        }
    }

    private function assertRoleInTenant(Role $role): void
    {
        if ((int) $role->tenant_id !== $this->context->id()) {
            abort(404);
        }
    }

    /** @param list<int> $ids @return \Illuminate\Support\Collection<int, Role> */
    private function rolesForTenant(array $ids)
    {
        $roles = Role::forCurrentTenant()->whereIn('id', $ids)->with('permissions')->get();
        if ($roles->count() !== count(array_unique($ids))) {
            abort(404); // a role id from another tenant or one that does not exist
        }

        return $roles;
    }

    /** @param list<string> $permissions @return list<string> */
    private function validPermissions(array $permissions): array
    {
        $permissions = array_values(array_unique($permissions));
        $invalid = array_diff($permissions, PermissionRegistry::names());
        if ($invalid) {
            throw new StaffChangeNotAllowed('Unknown permissions: '.implode(', ', $invalid));
        }

        return $permissions;
    }

    private function flush(User $user): void
    {
        $this->permissions->forget($user);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function flushAll(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
