<?php

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Filament\App\Pages\ModuleSettings;
use App\Filament\Platform\Resources\Plans\Pages\CreatePlan;
use App\Filament\Platform\Resources\Plans\Pages\EditPlan;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

function moduleTenant(array $modules = [Module::Hotels, Module::Visas]): array
{
    $plan = Plan::factory()->create();
    $plan->syncModules($modules);
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    $owner = staffWithRole($tenant, App\Domain\Staff\SystemRole::OrganisationAdmin);

    return [$tenant->refresh(), $owner];
}

it('lets the organisation owner open the modules page', function () {
    [$tenant, $owner] = moduleTenant();

    $this->actingAs($owner)->get("/app/{$tenant->slug}/settings/modules")
        ->assertOk()->assertSee('Hotel Booking')->assertSee('Not in your plan');
});

it('forbids staff without settings.modules from the modules page', function () {
    [$tenant] = moduleTenant();

    $this->actingAs(memberOf($tenant))->get("/app/{$tenant->slug}/settings/modules")->assertForbidden();
    $this->actingAs(staffWithRole($tenant, App\Domain\Staff\SystemRole::Manager))
        ->get("/app/{$tenant->slug}/settings/modules")->assertForbidden();
});

it('enables and disables modules through the page', function () {
    [$tenant, $owner] = moduleTenant();
    $this->actingAs($owner);
    Filament::setCurrentPanel('app');
    Filament::setTenant($tenant);
    actingInTenant($tenant);

    Livewire::test(ModuleSettings::class)->call('disableModule', 'hotels')->assertNotified();
    expect(app(ModuleAccess::class)->enabled(Module::Hotels, $tenant))->toBeFalse();

    Livewire::test(ModuleSettings::class)->call('enableModule', 'hotels');
    expect(app(ModuleAccess::class)->enabled(Module::Hotels, $tenant))->toBeTrue();
});

it('cannot enable a module outside the plan via a crafted Livewire call', function () {
    [$tenant, $owner] = moduleTenant([Module::Hotels]);
    $this->actingAs($owner);
    Filament::setCurrentPanel('app');
    Filament::setTenant($tenant);
    actingInTenant($tenant);

    Livewire::test(ModuleSettings::class)->call('enableModule', 'accounting');

    expect(app(ModuleAccess::class)->enabled(Module::Accounting, $tenant))->toBeFalse();
});

it('lets the platform assign modules to a plan, including dependencies', function () {
    $this->actingAs(platformUser());
    Filament::setCurrentPanel('platform');

    Livewire::test(CreatePlan::class)
        ->fillForm([
            'code' => 'mod-test', 'name' => 'Module Test', 'currency' => 'OMR', 'monthly_price' => '10', 'annual_price' => '100',
            'trial_days' => 14, 'grace_days' => 7, 'sort_order' => 0, 'modules' => ['credit', 'hotels'],
        ])
        ->call('create')->assertHasNoFormErrors();

    $plan = Plan::where('code', 'mod-test')->firstOrFail();
    expect(array_map(fn ($m) => $m->value, $plan->modules()))->toEqualCanonicalizing(['credit', 'accounting', 'hotels']);

    Livewire::test(EditPlan::class, ['record' => $plan->id])
        ->assertSchemaStateSet(['modules' => array_map(fn ($m) => $m->value, $plan->modules())])
        ->fillForm(['modules' => ['visas']])
        ->call('save')->assertHasNoFormErrors();

    expect(array_map(fn ($m) => $m->value, $plan->fresh()->modules()))->toBe(['visas']);
});
