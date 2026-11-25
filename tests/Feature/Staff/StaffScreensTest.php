<?php

use App\Domain\Modules\Module;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Filament\App\Resources\Roles\Pages\EditRole;
use App\Filament\App\Resources\Staff\Pages\CreateStaff;
use App\Filament\App\Resources\Staff\Pages\EditStaff;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['allows_custom_roles' => true, 'max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
});

function enterPanel(Tenant $tenant, User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($tenant);
    actingInTenant($tenant);
}

it('shows staff and roles screens to admins', function () {
    $this->actingAs($this->admin)->get("/app/{$this->tenant->slug}/staff")->assertOk()->assertSee($this->admin->email);
    $this->actingAs($this->admin)->get("/app/{$this->tenant->slug}/roles")->assertOk()->assertSee('Organisation Admin');
});

it('blocks staff screens by direct URL for users without permission', function () {
    $booking = staffWithRole($this->tenant, SystemRole::BookingStaff);

    $this->actingAs($booking)->get("/app/{$this->tenant->slug}/staff")->assertForbidden();
    $this->actingAs($booking)->get("/app/{$this->tenant->slug}/roles")->assertForbidden();
});

it('lets a manager view staff but not manage roles', function () {
    $manager = staffWithRole($this->tenant, SystemRole::Manager);

    $this->actingAs($manager)->get("/app/{$this->tenant->slug}/staff")->assertOk();
    $this->actingAs($manager)->get("/app/{$this->tenant->slug}/roles")->assertForbidden();
});

it('lists only members of the current tenant', function () {
    $other = Tenant::factory()->create();
    $stranger = memberOf($other, ['email' => 'stranger@other.test']);

    $this->actingAs($this->admin)->get("/app/{$this->tenant->slug}/staff")->assertDontSee('stranger@other.test');
    $this->actingAs($this->admin)->get("/app/{$this->tenant->slug}/staff/{$stranger->id}/edit")->assertNotFound();
});

it('adds a staff member from the form', function () {
    enterPanel($this->tenant, $this->admin);
    $cashier = app(RoleProvisioner::class)->role($this->tenant, SystemRole::Cashier);

    Livewire::test(CreateStaff::class)
        ->fillForm(['name' => 'Noor', 'email' => 'noor@agency.test', 'password' => 'temporary-pass-1', 'role_ids' => [$cashier->id]])
        ->call('create')->assertHasNoFormErrors();

    $noor = User::where('email', 'noor@agency.test')->firstOrFail();
    expect($noor->canAccessTenant($this->tenant))->toBeTrue()->and($noor->can('receipts.create'))->toBeTrue();
});

it('changes roles and deactivates from the edit page', function () {
    $member = staffWithRole($this->tenant, SystemRole::Cashier);
    enterPanel($this->tenant, $this->admin);
    $auditor = app(RoleProvisioner::class)->role($this->tenant, SystemRole::Auditor);

    Livewire::test(EditStaff::class, ['record' => $member->id])
        ->fillForm(['role_ids' => [$auditor->id]])->call('save')->assertHasNoFormErrors();
    expect($member->fresh()->roles->pluck('key')->all())->toBe(['auditor']);

    Livewire::test(EditStaff::class, ['record' => $member->id])->callAction('deactivate');
    expect($member->canAccessTenant($this->tenant))->toBeFalse();
});

it('edits role permissions from grouped checkboxes', function () {
    enterPanel($this->tenant, $this->admin);
    $cashier = app(RoleProvisioner::class)->role($this->tenant, SystemRole::Cashier);

    Livewire::test(EditRole::class, ['record' => $cashier->id])
        ->fillForm(['permission_groups' => collect(App\Filament\App\Resources\Roles\RoleResource::permissionGroups())
            ->keys()->mapWithKeys(fn ($g) => [Illuminate\Support\Str::slug($g, '_') => []])
            ->merge(['invoicing_billing' => ['receipts.view']])->all()])
        ->call('save')->assertHasNoFormErrors();

    expect($cashier->fresh()->permissions->pluck('name')->all())->toBe(['receipts.view']);
});

it('does not auto-attach new users to the tenant and allows adding the last seat', function () {
    $plan = Plan::factory()->create(['max_users' => 2]);
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    $admin = staffWithRole($tenant->refresh(), SystemRole::OrganisationAdmin);

    $this->actingAs($admin)->get("/app/{$tenant->slug}/staff")->assertOk(); // Filament tenant now set
    $unrelated = User::factory()->create();
    expect($unrelated->tenants()->count())->toBe(0);

    enterPanel($tenant, $admin);
    Livewire::test(CreateStaff::class)
        ->fillForm(['name' => 'Last', 'email' => 'last@agency.test', 'role_ids' => [app(RoleProvisioner::class)->role($tenant, SystemRole::Cashier)->id]])
        ->call('create')->assertHasNoFormErrors();

    expect($tenant->users()->count())->toBe(2);
});
