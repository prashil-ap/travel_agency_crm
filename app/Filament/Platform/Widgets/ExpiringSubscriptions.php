<?php

namespace App\Filament\Platform\Widgets;

use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Platform\Models\Subscription;
use App\Filament\Platform\Resources\Tenants\TenantResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class ExpiringSubscriptions extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Subscriptions needing attention (next 14 days, grace, trial ending)';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->hasPlatformAbility('subscriptions.view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Subscription::query()
                ->with(['tenant', 'plan'])
                ->where('is_current', true)
                ->where(fn ($q) => $q
                    ->where('status', SubscriptionStatus::Grace)
                    ->orWhere(fn ($q) => $q->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trial])
                        ->where('ends_at', '<=', now()->addDays(14))))
                ->orderBy('ends_at'))
            ->recordUrl(fn (Subscription $record) => TenantResource::getUrl('view', ['record' => $record->tenant]))
            ->columns([
                TextColumn::make('tenant.name'),
                TextColumn::make('plan.name'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state) => $state->label())
                    ->color(fn (SubscriptionStatus $state) => $state->color()),
                TextColumn::make('ends_at')->date()->description(fn ($record) => $record->ends_at?->diffForHumans()),
                TextColumn::make('grace_ends_at')->date()->placeholder('-'),
            ]);
    }
}
