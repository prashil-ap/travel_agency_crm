<?php

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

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

function actingInTenant(Tenant $tenant): Tenant
{
    app(TenantContext::class)->set($tenant);

    return $tenant;
}
