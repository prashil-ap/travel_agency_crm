<?php

namespace App\Filament\Platform\Pages;

use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Models\PlatformAuditLog;
use App\Domain\Platform\Models\Subscription;
use App\Domain\Platform\Services\PlatformMetrics;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Support\Icons\Heroicon;

/** Platform operations overview (tenants, subscriptions, revenue, health). No tenant business data. */
class Dashboard extends BaseDashboard
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.platform.pages.dashboard';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = -100;

    public function getWidgets(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function data(): array
    {
        $user = auth()->user();
        $m = app(PlatformMetrics::class);

        return [
            'tenants' => $m->tenantCounts(),
            'subs' => $m->subscriptionCounts(),
            'mrr' => $m->mrr(),
            'expiring' => $m->expiringWithin(14),
            'health' => $m->health(),
            'attention' => $user->hasPlatformAbility('subscriptions.view')
                ? Subscription::with(['tenant', 'plan'])->where('is_current', true)
                    ->where(fn ($q) => $q->where('status', SubscriptionStatus::Grace)
                        ->orWhere(fn ($q) => $q->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trial])->where('ends_at', '<=', now()->addDays(14))))
                    ->orderBy('ends_at')->limit(8)->get()
                : collect(),
            'activity' => $user->hasPlatformAbility('audit.view')
                ? PlatformAuditLog::with(['user', 'tenant'])->latest('created_at')->limit(10)->get()
                : collect(),
        ];
    }
}
