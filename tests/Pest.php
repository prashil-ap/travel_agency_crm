<?php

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

function actingInTenant(Tenant $tenant): Tenant
{
    app(TenantContext::class)->set($tenant);

    return $tenant;
}
