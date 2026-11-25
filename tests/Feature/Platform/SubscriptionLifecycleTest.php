<?php

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PaymentMethod;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Exceptions\InvalidSubscriptionOperation;
use App\Domain\Platform\Exceptions\PlanLimitExceeded;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\PlatformAuditLog;
use App\Domain\Platform\Models\Subscription;
use App\Domain\Platform\Models\SubscriptionEvent;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->service = app(SubscriptionService::class);
    $this->plan = Plan::factory()->create(['monthly_price' => '30.000', 'annual_price' => '300.000', 'trial_days' => 14, 'grace_days' => 7]);
    $this->tenant = Tenant::factory()->create();
    $this->actingAs(platformUser());
});

afterEach(fn () => Carbon::setTestNow());

it('starts a trial with the plan trial length and zero price', function () {
    Carbon::setTestNow('2026-01-01 10:00:00');
    $sub = $this->service->startTrial($this->tenant, $this->plan);

    expect($sub->status)->toBe(SubscriptionStatus::Trial)
        ->and($sub->price)->toBe('0.000')
        ->and($sub->trial_ends_at->toDateString())->toBe('2026-01-15')
        ->and(SubscriptionEvent::where('event', 'trial_started')->count())->toBe(1)
        ->and(PlatformAuditLog::where('action', 'subscription.trial_started')->count())->toBe(1);
});

it('activates monthly and annual plans with correct end and grace dates and price snapshot', function () {
    $monthly = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly, Carbon::parse('2026-01-31'));
    expect($monthly->ends_at->toDateString())->toBe('2026-02-28') // no month overflow
        ->and($monthly->grace_ends_at->toDateString())->toBe('2026-03-07')
        ->and($monthly->price)->toBe('30.000');

    $annual = $this->service->activate($this->tenant, $this->plan, BillingInterval::Annual, Carbon::parse('2026-03-01'));
    expect($annual->ends_at->toDateString())->toBe('2027-03-01')->and($annual->price)->toBe('300.000');
});

it('keeps exactly one current subscription and preserves history', function () {
    $this->service->startTrial($this->tenant, $this->plan);
    $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    expect(Subscription::where('tenant_id', $this->tenant->id)->count())->toBe(2)
        ->and(Subscription::where('tenant_id', $this->tenant->id)->where('is_current', true)->count())->toBe(1);
});

it('moves through grace to expired on schedule', function () {
    Carbon::setTestNow('2026-01-01');
    $sub = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    Carbon::setTestNow('2026-01-15');
    expect($this->service->refreshStatuses())->toBe(0);

    Carbon::setTestNow('2026-02-03'); // past ends_at (Feb 1), within 7-day grace
    $this->service->refreshStatuses();
    expect($sub->fresh()->status)->toBe(SubscriptionStatus::Grace);

    Carbon::setTestNow('2026-02-09');
    $this->service->refreshStatuses();
    expect($sub->fresh()->status)->toBe(SubscriptionStatus::Expired)
        ->and(SubscriptionEvent::where('event', 'status_changed')->count())->toBe(2);
});

it('expires a trial without grace', function () {
    Carbon::setTestNow('2026-01-01');
    $sub = $this->service->startTrial($this->tenant, $this->plan);

    Carbon::setTestNow('2026-01-16');
    $this->service->refreshStatuses();

    expect($sub->fresh()->status)->toBe(SubscriptionStatus::Expired);
});

it('runs the scheduled command', function () {
    Carbon::setTestNow('2026-01-01');
    $sub = $this->service->startTrial($this->tenant, $this->plan);
    Carbon::setTestNow('2026-02-01');

    $this->artisan('subscriptions:refresh-statuses')->expectsOutputToContain('Updated 1')->assertSuccessful();
    expect($sub->fresh()->status)->toBe(SubscriptionStatus::Expired);
});

it('renews from the current end date when still active, and from now when expired', function () {
    Carbon::setTestNow('2026-01-01');
    $sub = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    Carbon::setTestNow('2026-01-20');
    $sub = $this->service->renew($sub);
    expect($sub->ends_at->toDateString())->toBe('2026-03-01');

    Carbon::setTestNow('2026-06-01');
    $this->service->refreshStatuses();
    $sub = $this->service->renew($sub->fresh());
    expect($sub->status)->toBe(SubscriptionStatus::Active)->and($sub->ends_at->toDateString())->toBe('2026-07-01');
});

it('converts a trial to paid on renewal', function () {
    $sub = $this->service->startTrial($this->tenant, $this->plan);
    $sub = $this->service->renew($sub);

    expect($sub->status)->toBe(SubscriptionStatus::Active)->and($sub->price)->toBe('30.000');
});

it('upgrades and downgrades, recording the right event', function () {
    $sub = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);
    $bigger = Plan::factory()->create(['monthly_price' => '60.000', 'max_users' => 20]);

    $sub = $this->service->changePlan($sub, $bigger);
    expect($sub->plan_id)->toBe($bigger->id)->and($sub->price)->toBe('60.000');

    $this->service->changePlan($sub, $this->plan);
    expect(SubscriptionEvent::pluck('event')->all())->toContain('upgraded', 'downgraded');
});

it('blocks a downgrade when usage exceeds the new plan limits', function () {
    $sub = $this->service->activate($this->tenant, Plan::factory()->create(['max_users' => 10]), BillingInterval::Monthly);
    foreach (range(1, 3) as $i) {
        memberOf($this->tenant);
    }

    expect(fn () => $this->service->changePlan($sub, Plan::factory()->create(['max_users' => 2])))
        ->toThrow(PlanLimitExceeded::class);
});

it('suspends and reactivates, restoring the date-based status', function () {
    $sub = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    $sub = $this->service->suspend($sub, 'Non-payment');
    expect($sub->status)->toBe(SubscriptionStatus::Suspended)->and($sub->suspension_reason)->toBe('Non-payment');
    expect(fn () => $this->service->renew($sub))->toThrow(InvalidSubscriptionOperation::class);

    $sub = $this->service->reactivate($sub);
    expect($sub->status)->toBe(SubscriptionStatus::Active)->and($sub->suspension_reason)->toBeNull();
});

it('does not let suspended subscriptions be moved by the scheduler', function () {
    Carbon::setTestNow('2026-01-01');
    $sub = $this->service->suspend($this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly), 'x');

    Carbon::setTestNow('2026-03-01');
    $this->service->refreshStatuses();

    expect($sub->fresh()->status)->toBe(SubscriptionStatus::Suspended);
});

it('records immutable manual payments with 3-decimal precision and optional renewal', function () {
    Carbon::setTestNow('2026-01-01');
    $sub = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    $payment = $this->service->recordPayment($sub, [
        'amount' => '30.5', 'paid_on' => '2026-01-01', 'method' => PaymentMethod::BankTransfer, 'reference' => 'TRX-1',
    ], renew: true);

    expect($payment->amount)->toBe('30.500')
        ->and($payment->recorded_by)->toBe(auth()->id())
        ->and($sub->fresh()->ends_at->toDateString())->toBe('2026-03-01');

    expect(fn () => $payment->update(['amount' => '1.000']))->toThrow(LogicException::class);
    expect(fn () => $payment->delete())->toThrow(LogicException::class);
});

it('rejects zero or negative payments', function () {
    $sub = $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    expect(fn () => $this->service->recordPayment($sub, ['amount' => '0', 'paid_on' => '2026-01-01', 'method' => 'cash']))
        ->toThrow(InvalidSubscriptionOperation::class);
});

it('refuses to change a non-current subscription', function () {
    $old = $this->service->startTrial($this->tenant, $this->plan);
    $this->service->activate($this->tenant, $this->plan, BillingInterval::Monthly);

    expect(fn () => $this->service->suspend($old->fresh(), 'x'))->toThrow(InvalidSubscriptionOperation::class);
});

it('keeps subscription history and audit logs append-only', function () {
    $this->service->startTrial($this->tenant, $this->plan);

    expect(fn () => SubscriptionEvent::first()->delete())->toThrow(LogicException::class);
    expect(fn () => PlatformAuditLog::first()->update(['action' => 'x']))->toThrow(LogicException::class);
});
