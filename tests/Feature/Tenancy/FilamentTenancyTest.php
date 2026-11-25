<?php

use App\Domain\Parties\Models\Customer;
use App\Domain\Staff\Models\Role;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Filament\Facades\Filament;

/*
 * Regression: Filament's resource tenancy used to overwrite tenant_id with the *panel* tenant on
 * every model created while a panel tenant was set, even inside TenantContext::run() for another
 * tenant (seen when provisioning roles). TenantContext must always win.
 */
it('never lets the Filament panel tenant override the tenant context on create', function () {
    $panelTenant = subscribedTenant();
    $other = subscribedTenant();

    $member = memberOf($panelTenant);
    $this->actingAs($member)->get("/app/{$panelTenant->slug}")->assertOk(); // boots panel tenancy (registers Filament observers)
    Filament::setCurrentPanel('app');
    Filament::setTenant($panelTenant);
    actingInTenant($panelTenant);

    $customer = app(TenantContext::class)->run($other, fn () => Customer::factory()->create());
    $role = app(TenantContext::class)->run($other, fn () => Role::create(['name' => 'Desk', 'guard_name' => 'web', 'tenant_id' => $other->id]));

    expect($customer->tenant_id)->toBe($other->id)
        ->and($role->fresh()->tenant_id)->toBe($other->id);
});
