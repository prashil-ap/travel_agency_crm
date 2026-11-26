<?php

namespace App\Filament\Platform\Widgets;

use App\Domain\Platform\Services\PlatformMetrics;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PlatformStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return (bool) auth()->user()?->hasPlatformAbility('dashboard.view');
    }

    protected function getStats(): array
    {
        $m = app(PlatformMetrics::class);
        $tenants = $m->tenantCounts();
        $subs = $m->subscriptionCounts();
        $mrr = $m->mrr();
        $health = $m->health();

        return [
            Stat::make('Total tenants', $tenants['total'])
                ->description("{$tenants['active']} active · {$tenants['suspended']} suspended · {$tenants['inactive']} inactive"),
            Stat::make('Active subscriptions', $subs['active'])
                ->description("{$subs['grace']} in grace period")->color('success'),
            Stat::make('Trial accounts', $subs['trial'])->color('info'),
            Stat::make('Expired / suspended', $subs['expired'] + $subs['suspended'] + $subs['cancelled'])
                ->description("{$subs['expired']} expired · {$subs['suspended']} suspended · {$subs['cancelled']} cancelled")
                ->color('danger'),
            Stat::make('MRR', $mrr ? collect($mrr)->map(fn ($v, $c) => "$c $v")->implode(' · ') : 'OMR 0.000')
                ->description(__('Active + grace, annual plans ÷ 12')),
            Stat::make('Expiring in 14 days', $m->expiringWithin(14))->color('warning'),
            Stat::make('Queue health', ($health['failed_jobs'] ?? 0).' failed')
                ->description(($health['pending_jobs'] ?? 0).' pending jobs')
                ->color(($health['failed_jobs'] ?? 0) > 0 ? 'danger' : 'success'),
        ];
    }
}
