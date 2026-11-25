<?php

namespace App\Filament\Platform\Resources\Tenants\RelationManagers;

use App\Domain\Platform\Enums\SubscriptionStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Read-only: subscriptions change only through the actions on the tenant page. */
class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    protected static ?string $title = 'Subscription history';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('plan'))
            ->defaultSort('starts_at', 'desc')
            ->columns([
                TextColumn::make('plan.name'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (SubscriptionStatus $state) => $state->label())
                    ->color(fn (SubscriptionStatus $state) => $state->color()),
                TextColumn::make('billing_interval')->formatStateUsing(fn ($state) => $state->label()),
                TextColumn::make('price')->formatStateUsing(fn ($state, $record) => "{$record->currency} {$state}"),
                TextColumn::make('starts_at')->date(),
                TextColumn::make('ends_at')->date(),
                TextColumn::make('grace_ends_at')->date()->placeholder('-'),
                IconColumn::make('is_current')->boolean(),
            ]);
    }
}
