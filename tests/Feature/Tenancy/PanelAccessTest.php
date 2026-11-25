<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

it('lets a member open their tenant workspace', function () {
    $tenant = Tenant::factory()->create();

    $this->actingAs(memberOf($tenant))
        ->get("/app/{$tenant->slug}")
        ->assertOk();
});

it('blocks a user from another tenant workspace via URL manipulation', function () {
    $mine = Tenant::factory()->create();
    $theirs = Tenant::factory()->create();

    $this->actingAs(memberOf($mine))
        ->get("/app/{$theirs->slug}")
        ->assertNotFound();
});

it('blocks access to a suspended tenant', function () {
    $tenant = Tenant::factory()->suspended()->create();

    $this->actingAs(memberOf($tenant))
        ->get("/app/{$tenant->slug}")
        ->assertNotFound();
});

it('blocks a deactivated membership', function () {
    $tenant = Tenant::factory()->create();
    $user = memberOf($tenant);
    $tenant->users()->updateExistingPivot($user->id, ['is_active' => false]);

    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertNotFound();
});

it('does not give platform admins implicit tenant access', function () {
    $tenant = Tenant::factory()->create();
    $admin = User::factory()->create();
    $admin->forceFill(['is_platform_admin' => true])->save();

    $this->actingAs($admin)->get("/app/{$tenant->slug}")->assertNotFound();
});

it('restricts the platform panel to platform admins', function () {
    $tenant = Tenant::factory()->create();

    $this->actingAs(memberOf($tenant))->get('/platform')->assertForbidden();

    $admin = User::factory()->create();
    $admin->forceFill(['is_platform_admin' => true])->save();
    $this->actingAs($admin)->get('/platform')->assertOk();
});

it('blocks inactive users from all panels', function () {
    $tenant = Tenant::factory()->create();
    $user = memberOf($tenant, ['is_active' => false]);

    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertForbidden();
});

it('redirects guests to login', function () {
    $tenant = Tenant::factory()->create();

    $this->get("/app/{$tenant->slug}")->assertRedirect('/app/login');
});
