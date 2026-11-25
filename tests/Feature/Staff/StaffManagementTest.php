<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Modules\Module;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Exceptions\PlanLimitExceeded;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\Exceptions\StaffChangeNotAllowed;
use App\Domain\Staff\Models\Role;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\StaffService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

function staffTenant(array $plan = []): Tenant
{
    $p = Plan::factory()->create(['allows_custom_roles' => true, 'max_users' => null, ...$plan]);
    $p->syncModules(Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $p, BillingInterval::Monthly);

    return $tenant->refresh();
}

function roleId(Tenant $t, SystemRole $r): int
{
    return app(RoleProvisioner::class)->role($t, $r)->id;
}

beforeEach(function () {
    $this->tenant = staffTenant();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    actingInTenant($this->tenant);
    $this->actingAs($this->admin);
    $this->staff = app(StaffService::class);
});

it('adds staff with roles and audits it', function () {
    $user = $this->staff->addStaff($this->admin, 'Sara', 'Sara@Agency.test', 'temporary-pass-1', [roleId($this->tenant, SystemRole::BookingStaff)]);

    expect($user->email)->toBe('sara@agency.test')
        ->and($user->canAccessTenant($this->tenant))->toBeTrue()
        ->and($user->can('bookings.create'))->toBeTrue()
        ->and($user->can('accounting.view'))->toBeFalse()
        ->and(AuditLog::where('action', 'staff.added')->exists())->toBeTrue();
});

it('enforces the plan user limit', function () {
    $tenant = staffTenant(['max_users' => 2]);
    $admin = staffWithRole($tenant, SystemRole::OrganisationAdmin);
    actingInTenant($tenant);

    $this->staff->addStaff($admin, 'A', 'a@x.test', null, [roleId($tenant, SystemRole::Cashier)]);
    expect(fn () => $this->staff->addStaff($admin, 'B', 'b@x.test', null, [roleId($tenant, SystemRole::Cashier)]))
        ->toThrow(PlanLimitExceeded::class);
});

it('rejects roles from another tenant', function () {
    $other = staffTenant();
    app(RoleProvisioner::class)->provision($other);
    $foreignRole = Role::where('tenant_id', $other->id)->first();
    actingInTenant($this->tenant);

    expect(fn () => $this->staff->addStaff($this->admin, 'X', 'x@x.test', null, [$foreignRole->id]))
        ->toThrow(Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
});

it('prevents privilege escalation by staff managers', function () {
    // A custom role that can manage staff but holds few permissions itself.
    $limited = $this->staff->createRole($this->admin, 'Team lead', null, ['staff.view', 'staff.manage', 'customers.view']);
    $lead = memberOf($this->tenant);
    $this->staff->setRoles($this->admin, $lead, [$limited->id]);

    expect(fn () => $this->staff->addStaff($lead, 'Y', 'y@x.test', null, [roleId($this->tenant, SystemRole::OrganisationAdmin)]))
        ->toThrow(StaffChangeNotAllowed::class, 'cannot grant');

    expect(fn () => $this->staff->setRoles($lead, $lead, [roleId($this->tenant, SystemRole::Accountant)]))
        ->toThrow(StaffChangeNotAllowed::class);

    expect(fn () => $this->staff->deactivate($lead, $this->admin))->toThrow(StaffChangeNotAllowed::class);
});

it('prevents locking everyone out of staff management', function () {
    expect(fn () => $this->staff->setRoles($this->admin, $this->admin, [roleId($this->tenant, SystemRole::Manager)]))
        ->toThrow(StaffChangeNotAllowed::class, 'no active staff');

    $adminRole = app(RoleProvisioner::class)->role($this->tenant, SystemRole::OrganisationAdmin);
    $without = array_values(array_diff($adminRole->permissions->pluck('name')->all(), ['roles.manage']));
    expect(fn () => $this->staff->updateRole($this->admin, $adminRole, null, null, $without))
        ->toThrow(StaffChangeNotAllowed::class, 'no active staff');

    // Allowed once a second admin exists.
    staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    actingInTenant($this->tenant);
    $this->staff->setRoles($this->admin, $this->admin, [roleId($this->tenant, SystemRole::Manager)]);
    expect($this->admin->fresh()->can('roles.manage'))->toBeFalse();
});

it('deactivates and reactivates staff, blocking self-deactivation', function () {
    $user = $this->staff->addStaff($this->admin, 'Z', 'z@x.test', null, [roleId($this->tenant, SystemRole::Cashier)]);

    expect(fn () => $this->staff->deactivate($this->admin, $this->admin))->toThrow(StaffChangeNotAllowed::class, 'own account');

    $this->staff->deactivate($this->admin, $user);
    expect($user->canAccessTenant($this->tenant))->toBeFalse()->and($user->can('receipts.create'))->toBeFalse();

    $this->staff->reactivate($this->admin, $user);
    expect($user->canAccessTenant($this->tenant))->toBeTrue();
});

it('only allows custom roles when the plan includes them', function () {
    $tenant = staffTenant(['allows_custom_roles' => false]);
    $admin = staffWithRole($tenant, SystemRole::OrganisationAdmin);
    actingInTenant($tenant);

    expect(fn () => $this->staff->createRole($admin, 'Custom', null, ['customers.view']))
        ->toThrow(StaffChangeNotAllowed::class, 'custom roles');
});

it('creates, edits and deletes custom roles but never deletes default roles', function () {
    $role = $this->staff->createRole($this->admin, 'Visa desk', 'Visa team', ['visas.view', 'visas.create']);
    $this->staff->updateRole($this->admin, $role, 'Visa desk', 'Visa team', ['visas.view']);
    expect($role->fresh()->permissions->pluck('name')->all())->toBe(['visas.view']);

    expect(fn () => $this->staff->updateRole($this->admin, $role, null, null, ['not.a_permission']))
        ->toThrow(StaffChangeNotAllowed::class, 'Unknown');

    $member = memberOf($this->tenant);
    $this->staff->setRoles($this->admin, $member, [$role->id]);
    expect(fn () => $this->staff->deleteRole($this->admin, $role))->toThrow(StaffChangeNotAllowed::class, 'Remove this role');

    $this->staff->setRoles($this->admin, $member, [roleId($this->tenant, SystemRole::Cashier)]);
    $this->staff->deleteRole($this->admin, $role);
    expect(Role::find($role->id))->toBeNull();

    expect(fn () => $this->staff->deleteRole($this->admin, app(RoleProvisioner::class)->role($this->tenant, SystemRole::Auditor)))
        ->toThrow(StaffChangeNotAllowed::class, 'Default roles');
});

it('makes organisation admin permissions configurable', function () {
    staffWithRole($this->tenant, SystemRole::OrganisationAdmin); // second admin keeps lockout guard satisfied
    actingInTenant($this->tenant);
    $adminRole = app(RoleProvisioner::class)->role($this->tenant, SystemRole::OrganisationAdmin);
    $without = array_values(array_diff($adminRole->permissions->pluck('name')->all(), ['accounting.verify']));

    $this->staff->updateRole($this->admin, $adminRole, null, null, $without);

    $this->admin->unsetRelation('roles');
    app(App\Domain\Staff\TenantPermissions::class)->forget($this->admin);
    expect($this->admin->can('accounting.verify'))->toBeFalse();
});

it('assigns Organisation Admin to the owner at onboarding', function () {
    $this->actingAs(platformUser());
    $tenant = app(App\Domain\Platform\Services\TenantAdministration::class)->onboard(
        ['name' => 'Nizwa Trips'], Plan::factory()->create(), ['name' => 'O', 'email' => 'o@nizwa.test', 'password' => 'temporary-pass-1'],
    );
    actingInTenant($tenant);

    expect(User::where('email', 'o@nizwa.test')->first()->can('staff.manage'))->toBeTrue()
        ->and(Role::where('tenant_id', $tenant->id)->count())->toBe(6);
});
