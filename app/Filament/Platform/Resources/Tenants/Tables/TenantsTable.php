<?php

namespace App\Filament\Platform\Resources\Tenants\Tables;

use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Tenancy\Enums\TenantStatus;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TenantsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->description(fn ($record) => $record->slug),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (TenantStatus $state) => ucfirst($state->value))
                    ->color(fn (TenantStatus $state) => match ($state) {
                        TenantStatus::Active => 'success', TenantStatus::Suspended => 'danger', TenantStatus::Inactive => 'gray',
                    }),
                TextColumn::make('currentSubscription.plan.name')->label('Plan')->placeholder(__('None')),
                TextColumn::make('currentSubscription.status')->label('Subscription')->badge()
                    ->formatStateUsing(fn (?SubscriptionStatus $state) => $state?->label())
                    ->color(fn (?SubscriptionStatus $state) => $state?->color() ?? 'gray'),
                TextColumn::make('currentSubscription.ends_at')->label('Ends')->date()->sortable(),
                TextColumn::make('users_count')->counts(['users' => fn (Builder $q) => $q->where('tenant_user.is_active', true)])->label('Users'),
                TextColumn::make('country_code')->label('Country')->toggleable(),
                TextColumn::make('created_at')->date()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(TenantStatus::cases())->mapWithKeys(fn ($c) => [$c->value => ucfirst($c->value)])),
                SelectFilter::make('subscription_status')->label('Subscription')
                    ->options(collect(SubscriptionStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))
                    ->query(fn (Builder $query, array $data) => $data['value']
                        ? $query->whereHas('currentSubscription', fn ($q) => $q->where('status', $data['value']))
                        : $query),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
