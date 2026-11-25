<?php

use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\SubscriptionPayment;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Filament\Platform\Resources\Tenants\Pages\CreateTenant;
use App\Filament\Platform\Resources\Tenants\Pages\ViewTenant;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(fn () => Filament::setCurrentPanel('platform'));

it('creates a tenant from the onboarding form', function () {
    $this->actingAs(platformUser());
    $plan = Plan::factory()->create();

    Livewire::test(CreateTenant::class)
        ->fillForm([
            'name' => 'Sohar Holidays', 'country_code' => 'OM', 'timezone' => 'Asia/Muscat', 'base_currency' => 'OMR',
            'default_locale' => 'en', 'plan_id' => $plan->id,
            'owner_name' => 'Owner', 'owner_email' => 'owner@sohar.test', 'owner_password' => 'temporary-password-1',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $tenant = App\Domain\Tenancy\Models\Tenant::where('slug', 'sohar-holidays')->firstOrFail();
    expect($tenant->currentSubscription->status)->toBe(SubscriptionStatus::Trial);
});

it('records a payment and renews via the page action', function () {
    $tenant = subscribedTenant();
    $this->actingAs(platformUser(PlatformRole::SubscriptionAdmin));
    $endsBefore = $tenant->currentSubscription->ends_at;

    Livewire::test(ViewTenant::class, ['record' => $tenant->slug])
        ->callAction('recordPayment', data: ['amount' => '25', 'paid_on' => now()->toDateString(), 'method' => 'cash', 'renew' => true])
        ->assertHasNoActionErrors();

    expect(SubscriptionPayment::where('tenant_id', $tenant->id)->value('amount'))->toBe('25.000')
        ->and($tenant->currentSubscription()->first()->ends_at->gt($endsBefore))->toBeTrue();
});

it('suspends a subscription with a reason via the page action', function () {
    $tenant = subscribedTenant();
    $this->actingAs(platformUser());

    Livewire::test(ViewTenant::class, ['record' => $tenant->slug])
        ->callAction('suspendSubscription', data: ['reason' => 'Overdue'])
        ->assertHasNoActionErrors();

    expect($tenant->currentSubscription()->first()->status)->toBe(SubscriptionStatus::Suspended);
});

it('suspends a tenant account via the page action', function () {
    $tenant = subscribedTenant();
    $this->actingAs(platformUser());

    Livewire::test(ViewTenant::class, ['record' => $tenant->slug])
        ->callAction('suspendTenant', data: ['reason' => 'Compliance'])
        ->assertHasNoActionErrors();

    expect($tenant->fresh()->status)->toBe(TenantStatus::Suspended);
});

it('hides management actions from support admins', function () {
    $tenant = subscribedTenant();
    $this->actingAs(platformUser(PlatformRole::SupportAdmin));

    Livewire::test(ViewTenant::class, ['record' => $tenant->slug])
        ->assertActionHidden('renew')
        ->assertActionHidden('recordPayment')
        ->assertActionHidden('suspendSubscription')
        ->assertActionHidden('suspendTenant');
});

it('hides account actions from subscription admins', function () {
    $tenant = subscribedTenant();
    $this->actingAs(platformUser(PlatformRole::SubscriptionAdmin));

    Livewire::test(ViewTenant::class, ['record' => $tenant->slug])
        ->assertActionVisible('renew')
        ->assertActionHidden('suspendTenant');
});
