<?php

namespace App\Filament\Platform\Resources\Tenants\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SubscriptionEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptionEvents';

    protected static ?string $title = 'Subscription activity';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['fromPlan', 'toPlan', 'user']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime(),
                TextColumn::make('event')->badge()->formatStateUsing(fn ($state) => str_replace('_', ' ', $state)),
                TextColumn::make('from_status')->placeholder('-'),
                TextColumn::make('to_status')->placeholder('-'),
                TextColumn::make('fromPlan.name')->label('From plan')->placeholder('-'),
                TextColumn::make('toPlan.name')->label('To plan')->placeholder('-'),
                TextColumn::make('user.name')->label('By')->placeholder(__('System')),
            ]);
    }
}
