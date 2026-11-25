<?php

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Exceptions\PlanLimitExceeded;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\PlatformAuditLog;
use App\Domain\Platform\Services\PlatformMetrics;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Platform\Services\TenantAdministration;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

it('onboards a tenant with owner and trial in one transaction', function () {
    $this->actingAs(platformUser());
    $plan = Plan::factory()->create();

    $tenant = app(TenantAdministration::class)->onboard(
        ['name' => 'Muscat Travels LLC'], $plan, ['name' => 'Owner', 'email' => 'Owner@Muscat.test', 'password' => 'a-long-temp-password'],
    );

    $owner = User::where('email', 'owner@muscat.test')->first();
    expect($tenant->slug)->toBe('muscat-travels-llc')
        ->and($tenant->currentSubscription->status->value)->toBe('trial')
        ->and($owner->canAccessTenant($tenant))->toBeTrue()
        ->and(PlatformAuditLog::where('action', 'tenant.created')->where('tenant_id', $tenant->id)->exists())->toBeTrue();
});

it('enforces the plan user limit when adding members', function () {
    $tenant = subscribedTenant(['max_users' => 2]);
    $admin = app(TenantAdministration::class);

    $admin->addMember($tenant, User::factory()->create());
    $admin->addMember($tenant, User::factory()->create());

    expect(fn () => $admin->addMember($tenant, User::factory()->create()))->toThrow(PlanLimitExceeded::class);
});

it('treats a null limit as unlimited', function () {
    $tenant = subscribedTenant(['max_users' => null]);

    foreach (range(1, 6) as $i) {
        app(TenantAdministration::class)->addMember($tenant, User::factory()->create());
    }

    expect($tenant->users()->count())->toBe(6);
});

it('suspends and reactivates tenant accounts with audit', function () {
    $this->actingAs(platformUser());
    $tenant = subscribedTenant();
    $user = memberOf($tenant);
    $admin = app(TenantAdministration::class);

    $admin->suspend($tenant, 'Fraud review');
    expect($tenant->fresh()->status)->toBe(TenantStatus::Suspended);
    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertNotFound();

    $admin->reactivate($tenant);
    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertOk();

    expect(PlatformAuditLog::whereIn('action', ['tenant.suspended', 'tenant.reactivated'])->count())->toBe(2);
});

it('computes MRR from active and grace subscriptions only, normalising annual plans', function () {
    $service = app(SubscriptionService::class);
    $this->actingAs(platformUser());

    $service->activate(Tenant::factory()->create(), Plan::factory()->create(['monthly_price' => '30.000']), BillingInterval::Monthly);
    $service->activate(Tenant::factory()->create(), Plan::factory()->create(['annual_price' => '120.000']), BillingInterval::Annual);
    $service->startTrial(Tenant::factory()->create(), Plan::factory()->create());
    $suspended = $service->activate(Tenant::factory()->create(), Plan::factory()->create(['monthly_price' => '99.000']), BillingInterval::Monthly);
    $service->suspend($suspended, 'x');

    $m = app(PlatformMetrics::class);
    expect($m->mrr())->toBe(['OMR' => '40.000'])
        ->and($m->subscriptionCounts()['trial'])->toBe(1)
        ->and($m->subscriptionCounts()['suspended'])->toBe(1)
        ->and($m->tenantCounts()['total'])->toBe(4);
});

describe('platform role permissions', function () {
    it('lets each role reach the dashboard', function (PlatformRole $role) {
        $this->actingAs(platformUser($role))->get('/platform')->assertOk();
    })->with(PlatformRole::cases());

    it('lets every platform role view tenants and audit logs', function (PlatformRole $role) {
        $this->actingAs(platformUser($role))->get('/platform/tenants')->assertOk();
        $this->actingAs(platformUser($role))->get('/platform/audit-logs')->assertOk();
    })->with(PlatformRole::cases());

    it('only lets super admins create tenants', function () {
        $this->actingAs(platformUser(PlatformRole::SuperAdmin))->get('/platform/tenants/create')->assertOk();
        $this->actingAs(platformUser(PlatformRole::SubscriptionAdmin))->get('/platform/tenants/create')->assertForbidden();
        $this->actingAs(platformUser(PlatformRole::SupportAdmin))->get('/platform/tenants/create')->assertForbidden();
    });

    it('lets super and subscription admins manage plans, but not support', function () {
        $this->actingAs(platformUser(PlatformRole::SuperAdmin))->get('/platform/plans/create')->assertOk();
        $this->actingAs(platformUser(PlatformRole::SubscriptionAdmin))->get('/platform/plans/create')->assertOk();
        $this->actingAs(platformUser(PlatformRole::SupportAdmin))->get('/platform/plans/create')->assertForbidden();
    });

    it('maps abilities correctly', function () {
        $support = platformUser(PlatformRole::SupportAdmin);
        $billing = platformUser(PlatformRole::SubscriptionAdmin);
        $tenant = Tenant::factory()->create();

        expect($support->can('manageSubscription', $tenant))->toBeFalse()
            ->and($support->can('suspend', $tenant))->toBeFalse()
            ->and($billing->can('manageSubscription', $tenant))->toBeTrue()
            ->and($billing->can('recordPayment', $tenant))->toBeTrue()
            ->and($billing->can('suspend', $tenant))->toBeFalse()
            ->and(platformUser()->can('delete', $tenant))->toBeFalse();
    });

    it('denies tenant users and inactive platform users', function () {
        $this->actingAs(memberOf(subscribedTenant()))->get('/platform/tenants')->assertForbidden();

        $inactive = platformUser();
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($inactive)->get('/platform/tenants')->assertForbidden();
    });

    it('prevents deleting plans that have subscriptions', function () {
        $tenant = subscribedTenant();

        expect(platformUser()->can('delete', $tenant->currentSubscription->plan))->toBeFalse()
            ->and(platformUser()->can('delete', Plan::factory()->create()))->toBeTrue();
    });
});

it('renders tenant view and edit pages for super admin', function () {
    $tenant = subscribedTenant();

    $this->actingAs(platformUser())->get("/platform/tenants/{$tenant->slug}")->assertOk()->assertSee($tenant->name);
    $this->actingAs(platformUser())->get("/platform/tenants/{$tenant->slug}/edit")->assertOk();
});

it('renders the dashboard widgets with real data', function () {
    Illuminate\Support\Carbon::setTestNow('2026-01-01');
    $service = app(SubscriptionService::class);
    $this->actingAs(platformUser());
    $graceTenant = Tenant::factory()->create(['name' => 'Grace Period Travel']);
    $service->activate($graceTenant, Plan::factory()->create(['monthly_price' => '20.000']), BillingInterval::Monthly);
    Illuminate\Support\Carbon::setTestNow('2026-02-03');
    $service->refreshStatuses();

    $this->get('/platform')->assertOk();
    Livewire\Livewire::test(App\Filament\Platform\Widgets\PlatformStatsOverview::class)->assertSee('Total tenants')->assertSee('OMR 20.000');
    Livewire\Livewire::test(App\Filament\Platform\Widgets\ExpiringSubscriptions::class)->assertSee('Grace Period Travel');
    Livewire\Livewire::test(App\Filament\Platform\Widgets\RecentPlatformActivity::class)->assertSee('subscription.activated');

    Illuminate\Support\Carbon::setTestNow();
});
