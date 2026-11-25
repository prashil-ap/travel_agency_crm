<?php

namespace App\Filament\Platform\Resources\Tenants\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptionPayments';

    protected static ?string $title = 'Subscription payments';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('recorder'))
            ->defaultSort('paid_on', 'desc')
            ->columns([
                TextColumn::make('paid_on')->date(),
                TextColumn::make('amount')->formatStateUsing(fn ($state, $record) => "{$record->currency} {$state}"),
                TextColumn::make('method')->formatStateUsing(fn ($state) => $state->label()),
                TextColumn::make('reference')->placeholder('-'),
                TextColumn::make('period_start')->date()->placeholder('-'),
                TextColumn::make('period_end')->date()->placeholder('-'),
                TextColumn::make('recorder.name')->label('Recorded by'),
                TextColumn::make('notes')->limit(40)->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
