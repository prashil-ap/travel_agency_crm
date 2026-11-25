<?php

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Models\Subscription;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Real figures for the platform dashboard, derived from subscription records (no placeholders). */
class PlatformMetrics
{
    public function tenantCounts(): array
    {
        $byStatus = Tenant::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return [
            'total' => (int) $byStatus->sum(),
            'active' => (int) ($byStatus[TenantStatus::Active->value] ?? 0),
            'suspended' => (int) ($byStatus[TenantStatus::Suspended->value] ?? 0),
            'inactive' => (int) ($byStatus[TenantStatus::Inactive->value] ?? 0),
        ];
    }

    public function subscriptionCounts(): array
    {
        $byStatus = Subscription::query()->where('is_current', true)
            ->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return collect(SubscriptionStatus::cases())
            ->mapWithKeys(fn ($s) => [$s->value => (int) ($byStatus[$s->value] ?? 0)])
            ->all();
    }

    /**
     * Monthly recurring revenue per currency from current paid subscriptions (active + grace).
     * Annual prices are normalised to /12. Returned as 3-decimal strings.
     *
     * @return array<string, string>
     */
    public function mrr(): array
    {
        $rows = Subscription::query()
            ->where('is_current', true)
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Grace])
            ->get(['price', 'currency', 'billing_interval']);

        $totals = [];
        foreach ($rows as $row) {
            $monthly = $row->billing_interval === BillingInterval::Annual
                ? bcdiv((string) $row->price, '12', 6)
                : (string) $row->price;
            $totals[$row->currency] = bcadd($totals[$row->currency] ?? '0', $monthly, 6);
        }

        return array_map(fn ($v) => bcadd($v, '0', 3), $totals);
    }

    public function expiringWithin(int $days): int
    {
        return Subscription::query()->where('is_current', true)
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trial])
            ->whereBetween('ends_at', [now(), now()->addDays($days)])
            ->count();
    }

    public function health(): array
    {
        return [
            'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : null,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null,
        ];
    }
}
