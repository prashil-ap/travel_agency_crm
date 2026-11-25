<?php

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\Exceptions\SelfApprovalNotAllowed;
use App\Domain\Staff\Models\Role;
use App\Domain\Staff\PermissionRegistry;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\SeparationOfDuties;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Permission;

function fullTenant(): Tenant
{
    $plan = Plan::factory()->create(['allows_custom_roles' => true, 'max_users' => null]);
    $plan->syncModules(Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);

    return $tenant->refresh();
}

describe('catalogue and default roles', function () {
    it('maps every permission to an existing module or to settings', function () {
        foreach (PermissionRegistry::all() as $name => $def) {
            expect($name)->toMatch('/^[a-z_]+\.[a-z_]+$/');
            expect($def['module'] === null || $def['module'] instanceof Module)->toBeTrue();
        }
    });

    it('only references catalogue permissions in default roles', function () {
        foreach (SystemRole::cases() as $role) {
            expect(array_diff($role->defaultPermissions(), PermissionRegistry::names()))->toBe([]);
        }
    });

    it('provisions the six default roles per tenant, idempotently and without overwriting edits', function () {
        $tenant = fullTenant();
        $p = app(RoleProvisioner::class);
        $p->provision($tenant);

        $role = $p->role($tenant, SystemRole::Cashier);
        actingInTenant($tenant);
        $role->syncPermissions(['receipts.view']);

        $p->provision($tenant);
        expect(Role::where('tenant_id', $tenant->id)->count())->toBe(6)
            ->and($role->fresh()->permissions->pluck('name')->all())->toBe(['receipts.view'])
            ->and(Permission::count())->toBe(count(PermissionRegistry::names()));
    });

    it('keeps booking staff away from accounting, and gives accountants verification', function () {
        expect(SystemRole::BookingStaff->defaultPermissions())->not->toContain('accounting.view', 'accounting.verify', 'expenses.view')
            ->and(SystemRole::Accountant->defaultPermissions())->toContain('accounting.verify', 'accounting.view', 'credit.override_limit')
            ->and(SystemRole::Cashier->defaultPermissions())->toContain('receipts.create', 'accounting.cash')
            ->and(SystemRole::Cashier->defaultPermissions())->not->toContain('accounting.verify')
            ->and(SystemRole::Manager->defaultPermissions())->not->toContain('accounting.verify', 'roles.manage', 'settings.manage');
    });

    it('gives auditors read-only permissions', function () {
        foreach (SystemRole::Auditor->defaultPermissions() as $perm) {
            expect($perm)->toMatch('/\.(view|export|financial|reports|advanced)$/');
        }
    });
});

describe('permission checks', function () {
    it('grants by role in the current tenant only', function () {
        $tenant = fullTenant();
        $user = staffWithRole($tenant, SystemRole::BookingStaff);
        actingInTenant($tenant);

        expect($user->can('bookings.create'))->toBeTrue()
            ->and($user->can('accounting.view'))->toBeFalse()
            ->and($user->can('staff.manage'))->toBeFalse();
    });

    it('does not leak a role from one tenant into another', function () {
        $a = fullTenant();
        $b = fullTenant();
        $user = staffWithRole($a, SystemRole::OrganisationAdmin);
        $b->users()->attach($user, ['is_active' => true]); // member of B with no role

        actingInTenant($a);
        expect($user->can('customers.delete'))->toBeTrue();

        actingInTenant($b);
        expect($user->can('customers.delete'))->toBeFalse();

        actingInTenant($a);
        expect($user->can('customers.delete'))->toBeTrue();
    });

    it('denies everything without a tenant context', function () {
        $tenant = fullTenant();
        $user = staffWithRole($tenant, SystemRole::OrganisationAdmin);
        app(App\Domain\Tenancy\TenantContext::class)->forget();

        expect($user->can('customers.view'))->toBeFalse();
    });

    it('denies permissions of a disabled module even if the role grants them', function () {
        $tenant = fullTenant();
        $user = staffWithRole($tenant, SystemRole::OrganisationAdmin);
        actingInTenant($tenant);
        expect($user->can('hotels.create'))->toBeTrue();

        app(ModuleAccess::class)->disable($tenant, Module::Hotels);
        expect($user->can('hotels.create'))->toBeFalse()
            ->and($user->can('customers.create'))->toBeTrue();
    });

    it('denies deactivated members and inactive users', function () {
        $tenant = fullTenant();
        $user = staffWithRole($tenant, SystemRole::OrganisationAdmin);
        actingInTenant($tenant);

        $tenant->users()->updateExistingPivot($user->id, ['is_active' => false]);
        expect($user->can('customers.view'))->toBeFalse();

        $tenant->users()->updateExistingPivot($user->id, ['is_active' => true]);
        $user->forceFill(['is_active' => false])->save();
        expect($user->can('customers.view'))->toBeFalse();
    });

    it('never lets platform roles satisfy tenant permissions', function () {
        $tenant = fullTenant();
        app(RoleProvisioner::class)->provision($tenant);
        actingInTenant($tenant);

        expect(platformUser()->can('customers.view'))->toBeFalse();
    });

    it('leaves non-catalogue abilities to policies', function () {
        actingInTenant(fullTenant());

        expect(platformUser()->can('viewAny', Tenant::class))->toBeTrue();
    });

    it('prevents a team id that differs from the tenant context', function () {
        actingInTenant(fullTenant());

        expect(fn () => setPermissionsTeamId(999999))->toThrow(LogicException::class);
    });
});

describe('separation of duties', function () {
    it('blocks users from approving their own entries', function () {
        $user = App\Models\User::factory()->create();
        $other = App\Models\User::factory()->create();
        $entry = new class extends Model { protected $guarded = []; };
        $entry->forceFill(['created_by' => $user->id]);

        $sod = app(SeparationOfDuties::class);
        expect(fn () => $sod->assertNotCreator($user, $entry))->toThrow(SelfApprovalNotAllowed::class);
        $sod->assertNotCreator($other, $entry); // no exception
        expect($sod->isCreator($other, $entry))->toBeFalse();
    });
});
