<?php

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

it('blocks the workspace when there is no subscription', function () {
    $tenant = Tenant::factory()->create();

    $this->actingAs(memberOf($tenant))->get("/app/{$tenant->slug}")
        ->assertStatus(402)->assertSee('subscription not found');
});

it('allows trial, then blocks after trial expiry, then restores on renewal without data loss', function () {
    $service = app(SubscriptionService::class);
    Carbon::setTestNow('2026-01-01');
    $tenant = Tenant::factory()->create();
    $sub = $service->startTrial($tenant, Plan::factory()->create(['trial_days' => 14]));
    $user = memberOf($tenant);

    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertOk();

    Carbon::setTestNow('2026-01-20');
    $service->refreshStatuses();
    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertStatus(402)->assertSee('expired');

    $this->actingAs(platformUser());
    $service->renew($sub->fresh());
    $this->actingAs($user)->get("/app/{$tenant->slug}")->assertOk();
});

it('allows access in grace period and shows a warning banner', function () {
    $service = app(SubscriptionService::class);
    Carbon::setTestNow('2026-01-01');
    $tenant = Tenant::factory()->create();
    $service->activate($tenant, Plan::factory()->create(['grace_days' => 7]), BillingInterval::Monthly);

    Carbon::setTestNow('2026-02-03');
    $service->refreshStatuses();

    $this->actingAs(memberOf($tenant))->get("/app/{$tenant->slug}")
        ->assertOk()->assertSee('Please renew to avoid interruption');
});

it('blocks suspended and cancelled subscriptions', function (string $op) {
    $tenant = subscribedTenant();
    $service = app(SubscriptionService::class);
    $this->actingAs(platformUser());
    $op === 'suspend' ? $service->suspend($tenant->currentSubscription, 'x') : $service->cancel($tenant->currentSubscription);

    $this->actingAs(memberOf($tenant))->get("/app/{$tenant->slug}")->assertStatus(402);
})->with(['suspend', 'cancel']);
