<?php

namespace App\Domain\Platform\Services;

use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PaymentMethod;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Exceptions\InvalidSubscriptionOperation;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\Subscription;
use App\Domain\Platform\Models\SubscriptionEvent;
use App\Domain\Platform\Models\SubscriptionPayment;
use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only place subscription state changes. Every change writes a SubscriptionEvent and a PlatformAuditLog.
 */
class SubscriptionService
{
    public function __construct(private PlatformAudit $audit, private UsageLimiter $usage) {}

    public function startTrial(Tenant $tenant, Plan $plan, ?CarbonInterface $now = null): Subscription
    {
        $now ??= now();

        return DB::transaction(function () use ($tenant, $plan, $now) {
            $this->retireCurrent($tenant);

            $sub = Subscription::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Trial,
                'billing_interval' => BillingInterval::Monthly,
                'price' => '0.000',
                'currency' => $plan->currency,
                'starts_at' => $now,
                'trial_ends_at' => $now->copy()->addDays($plan->trial_days),
                'ends_at' => $now->copy()->addDays($plan->trial_days),
            ]);

            $this->record($sub, 'trial_started', toPlan: $plan, to: SubscriptionStatus::Trial);

            return $sub;
        });
    }

    public function activate(Tenant $tenant, Plan $plan, BillingInterval $interval, ?CarbonInterface $startsAt = null): Subscription
    {
        $startsAt ??= now();

        return DB::transaction(function () use ($tenant, $plan, $interval, $startsAt) {
            $this->usage->assertFits($tenant, $plan);
            $previous = $this->retireCurrent($tenant);
            $endsAt = $interval->addTo($startsAt);

            $sub = Subscription::create([
                'tenant_id' => $tenant->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active,
                'billing_interval' => $interval,
                'price' => $plan->priceFor($interval),
                'currency' => $plan->currency,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'grace_ends_at' => $endsAt->copy()->addDays($plan->grace_days),
            ]);

            $this->record($sub, 'activated', fromPlan: $previous?->plan, toPlan: $plan, from: $previous?->status, to: SubscriptionStatus::Active);

            return $sub;
        });
    }

    /** Extend by one billing interval from the later of now or the current end date. */
    public function renew(Subscription $sub): Subscription
    {
        return DB::transaction(function () use ($sub) {
            $sub = Subscription::lockForUpdate()->findOrFail($sub->id);
            $this->assertCurrent($sub);

            if ($sub->status === SubscriptionStatus::Suspended) {
                throw new InvalidSubscriptionOperation('Reactivate the suspended subscription before renewing.');
            }

            $from = $sub->status;
            $base = $sub->ends_at && $sub->ends_at->isFuture() && $from !== SubscriptionStatus::Trial ? $sub->ends_at : now();
            $endsAt = $sub->billing_interval->addTo($base);

            $sub->update([
                'status' => SubscriptionStatus::Active,
                'price' => $sub->plan->priceFor($sub->billing_interval),
                'trial_ends_at' => $from === SubscriptionStatus::Trial ? now() : $sub->trial_ends_at,
                'ends_at' => $endsAt,
                'grace_ends_at' => $endsAt->copy()->addDays($sub->plan->grace_days),
                'cancelled_at' => null,
            ]);

            $this->record($sub, 'renewed', from: $from, to: SubscriptionStatus::Active, meta: ['ends_at' => $endsAt->toIso8601String()]);

            return $sub;
        });
    }

    /** Upgrade or downgrade; keeps the current period dates. Downgrades must fit current usage. */
    public function changePlan(Subscription $sub, Plan $plan, ?BillingInterval $interval = null): Subscription
    {
        return DB::transaction(function () use ($sub, $plan, $interval) {
            $sub = Subscription::lockForUpdate()->findOrFail($sub->id);
            $this->assertCurrent($sub);

            if ($sub->plan_id === $plan->id && ($interval === null || $interval === $sub->billing_interval)) {
                throw new InvalidSubscriptionOperation('The subscription is already on this plan.');
            }

            $this->usage->assertFits($sub->tenant, $plan);

            $oldPlan = $sub->plan;
            $interval ??= $sub->billing_interval;
            $newPrice = $plan->priceFor($interval);
            $event = bccomp($newPrice, (string) $sub->price, 3) >= 0 ? 'upgraded' : 'downgraded';

            $sub->update([
                'plan_id' => $plan->id,
                'billing_interval' => $interval,
                'price' => $sub->status === SubscriptionStatus::Trial ? '0.000' : $newPrice,
            ]);

            $this->record($sub->refresh(), $event, fromPlan: $oldPlan, toPlan: $plan, from: $sub->status, to: $sub->status);

            return $sub;
        });
    }

    public function suspend(Subscription $sub, string $reason): Subscription
    {
        return DB::transaction(function () use ($sub, $reason) {
            $sub = Subscription::lockForUpdate()->findOrFail($sub->id);
            $this->assertCurrent($sub);
            $from = $sub->status;

            $sub->update(['status' => SubscriptionStatus::Suspended, 'suspended_at' => now(), 'suspension_reason' => $reason]);
            $this->record($sub, 'suspended', from: $from, to: SubscriptionStatus::Suspended, meta: ['reason' => $reason]);

            return $sub;
        });
    }

    public function reactivate(Subscription $sub): Subscription
    {
        return DB::transaction(function () use ($sub) {
            $sub = Subscription::lockForUpdate()->findOrFail($sub->id);
            $this->assertCurrent($sub);

            if ($sub->status !== SubscriptionStatus::Suspended) {
                throw new InvalidSubscriptionOperation('Only suspended subscriptions can be reactivated.');
            }

            $sub->update(['suspended_at' => null, 'suspension_reason' => null]);
            $to = $this->statusByDates($sub);
            $sub->update(['status' => $to]);
            $this->record($sub, 'reactivated', from: SubscriptionStatus::Suspended, to: $to);

            return $sub;
        });
    }

    public function cancel(Subscription $sub, ?string $reason = null): Subscription
    {
        return DB::transaction(function () use ($sub, $reason) {
            $sub = Subscription::lockForUpdate()->findOrFail($sub->id);
            $this->assertCurrent($sub);
            $from = $sub->status;

            $sub->update(['status' => SubscriptionStatus::Cancelled, 'cancelled_at' => now()]);
            $this->record($sub, 'cancelled', from: $from, to: SubscriptionStatus::Cancelled, meta: ['reason' => $reason]);

            return $sub;
        });
    }

    /**
     * @param  array{amount:string, paid_on:string, method:PaymentMethod|string, reference?:?string, notes?:?string, period_start?:?string, period_end?:?string}  $data
     */
    public function recordPayment(Subscription $sub, array $data, bool $renew = false): SubscriptionPayment
    {
        if (! is_numeric($data['amount']) || bccomp((string) $data['amount'], '0', 3) <= 0) {
            throw new InvalidSubscriptionOperation('Payment amount must be greater than zero.');
        }

        return DB::transaction(function () use ($sub, $data, $renew) {
            $payment = SubscriptionPayment::create([
                'tenant_id' => $sub->tenant_id,
                'subscription_id' => $sub->id,
                'amount' => bcadd((string) $data['amount'], '0', 3),
                'currency' => $sub->currency,
                'paid_on' => $data['paid_on'],
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'period_start' => $data['period_start'] ?? null,
                'period_end' => $data['period_end'] ?? null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => auth()->id() ?? throw new InvalidSubscriptionOperation('A user must record payments.'),
            ]);

            $this->record($sub, 'payment_recorded', meta: ['payment_id' => $payment->id, 'amount' => $payment->amount]);

            if ($renew) {
                $this->renew($sub);
            }

            return $payment;
        });
    }

    /** Date-driven status transitions (trial/active -> grace -> expired). Run by the scheduler. */
    public function refreshStatuses(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $changed = 0;

        Subscription::query()
            ->where('is_current', true)
            ->whereIn('status', [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Grace])
            ->with('plan')
            ->chunkById(200, function ($subs) use ($now, &$changed) {
                foreach ($subs as $sub) {
                    $to = $this->statusByDates($sub, $now);

                    if ($to !== $sub->status) {
                        DB::transaction(function () use ($sub, $to) {
                            $from = $sub->status;
                            $sub->update(['status' => $to]);
                            $this->record($sub, 'status_changed', from: $from, to: $to, meta: ['automatic' => true]);
                        });
                        $changed++;
                    }
                }
            });

        return $changed;
    }

    public function statusByDates(Subscription $sub, ?CarbonInterface $now = null): SubscriptionStatus
    {
        $now ??= now();

        if ($sub->trial_ends_at && $sub->status === SubscriptionStatus::Trial) {
            return $now->lt($sub->trial_ends_at) ? SubscriptionStatus::Trial : SubscriptionStatus::Expired;
        }

        if ($sub->ends_at === null || $now->lt($sub->ends_at)) {
            return SubscriptionStatus::Active;
        }

        return $sub->grace_ends_at && $now->lt($sub->grace_ends_at) ? SubscriptionStatus::Grace : SubscriptionStatus::Expired;
    }

    private function retireCurrent(Tenant $tenant): ?Subscription
    {
        $current = Subscription::where('tenant_id', $tenant->id)->where('is_current', true)->lockForUpdate()->first();
        $current?->update(['is_current' => false]);

        return $current;
    }

    private function assertCurrent(Subscription $sub): void
    {
        if (! $sub->is_current) {
            throw new InvalidSubscriptionOperation('Only the current subscription can be changed.');
        }
    }

    private function record(
        Subscription $sub,
        string $event,
        ?Plan $fromPlan = null,
        ?Plan $toPlan = null,
        ?SubscriptionStatus $from = null,
        ?SubscriptionStatus $to = null,
        array $meta = [],
    ): void {
        // Plan or status changed: recompute module entitlements for this tenant.
        DB::afterCommit(fn () => app(ModuleAccess::class)->flush($sub->tenant_id));
        app(ModuleAccess::class)->flush($sub->tenant_id);

        SubscriptionEvent::create([
            'tenant_id' => $sub->tenant_id,
            'subscription_id' => $sub->id,
            'event' => $event,
            'from_plan_id' => $fromPlan?->id,
            'to_plan_id' => $toPlan?->id,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'meta' => $meta ?: null,
            'user_id' => auth()->id(),
        ]);

        $this->audit->log("subscription.{$event}", $sub, properties: array_filter([
            'from_status' => $from?->value, 'to_status' => $to?->value,
            'from_plan' => $fromPlan?->code, 'to_plan' => $toPlan?->code, ...$meta,
        ], fn ($v) => $v !== null));
    }
}
