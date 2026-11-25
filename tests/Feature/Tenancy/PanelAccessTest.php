<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

it('lets a member open their tenant workspace', function () {
    $tenant = subscribedTenant();

    $this->actingAs(memberOf($tenant))
        ->get("/app/{$tenant->slug}")
        ->assertOk();
});

it('blocks a user from another tenant workspace via URL manipulation', function () {
    $mine = subscribedTenant();
    $theirs = subscribedTenant();

    $this->actingAs(memberOf($mine))
        ->get("/app/{$theirs->slug}")
        ->assertNotFound();
});

it('blocks access to a suspended tenant', function () {
    $tenant = subscribedTenant(tenantAttributes: ['status' => 'suspended']);

    $this->actingAs(memberOf($tenant))
        ->get("/app/{$tenant->slug}")
        ->assertNotFound();
});

it('blocks a deactivated membership', function () {
    $tenant = subscribedTenant();
    $user = memberOf($tenant);
    $tenant->users()->updateExistingPivot($user->id, ['is_active' => false]);

    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertNotFound();
});

it('does not give platform admins implicit tenant access', function () {
    $tenant = subscribedTenant();
    $admin = User::factory()->create();
    $admin->forceFill(['platform_role' => 'super_admin'])->save();

    $this->actingAs($admin)->get("/app/{$tenant->slug}")->assertNotFound();
});

it('restricts the platform panel to platform admins', function () {
    $tenant = subscribedTenant();

    $this->actingAs(memberOf($tenant))->get('/platform')->assertForbidden();

    $admin = User::factory()->create();
    $admin->forceFill(['platform_role' => 'super_admin'])->save();
    $this->actingAs($admin)->get('/platform')->assertOk();
});

it('blocks inactive users from all panels', function () {
    $tenant = subscribedTenant();
    $user = memberOf($tenant, ['is_active' => false]);

    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertForbidden();
});

it('redirects guests to login', function () {
    $tenant = subscribedTenant();

    $this->get("/app/{$tenant->slug}")->assertRedirect('/app/login');
});
