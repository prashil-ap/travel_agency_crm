<?php

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\SystemRole;
use App\Domain\Staff\TenantPermissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Performance'); // Performance runs only with PERF=1 (not in the default suites)

/** Create a user who is an active member of the given tenant. */
function memberOf(Tenant $tenant, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $tenant->users()->attach($user, ['is_active' => true]);

    return $user;
}

/** A tenant with an active paid subscription (so the workspace is accessible). */
function subscribedTenant(array $planAttributes = [], array $tenantAttributes = []): Tenant
{
    $tenant = Tenant::factory()->create($tenantAttributes);
    app(SubscriptionService::class)->activate($tenant, Plan::factory()->create($planAttributes), BillingInterval::Monthly);

    return $tenant->refresh();
}

function platformUser(PlatformRole|string $role = PlatformRole::SuperAdmin): User
{
    $user = User::factory()->create();
    $user->forceFill(['platform_role' => $role])->save();

    return $user;
}

/** Provision default roles and return an active member holding the given system role(s). */
function staffWithRole(Tenant $tenant, SystemRole|array $roles, array $attributes = []): User
{
    app(RoleProvisioner::class)->provision($tenant);
    $user = memberOf($tenant, $attributes);

    app(TenantContext::class)->run($tenant, function () use ($tenant, $user, $roles) {
        foreach (is_array($roles) ? $roles : [$roles] as $role) {
            $user->assignRole(app(RoleProvisioner::class)->role($tenant, $role));
        }
    });
    app(TenantPermissions::class)->forget($user);

    return $user;
}

function actingInTenant(Tenant $tenant): Tenant
{
    app(TenantContext::class)->set($tenant);

    return $tenant;
}

/**
 * Turn accountant verification off for a tenant so postings reach the ledger at once.
 * Used by tests that exercise posting rules rather than the verification workflow.
 */
function postWithoutVerification(Tenant $tenant): Tenant
{
    $settings = $tenant->settings ?? [];
    $settings['accounting'] = array_merge($settings['accounting'] ?? [], ['require_verification' => false]);
    $tenant->forceFill(['settings' => $settings])->save();

    return actingInTenant($tenant->refresh());
}
