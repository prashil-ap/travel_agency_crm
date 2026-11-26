<?php

namespace App\Filament\Platform\Resources\Plans\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn ($record) => $record->code),
                TextColumn::make('monthly_price')->formatStateUsing(fn ($state, $record) => "{$record->currency} {$state}")->sortable(),
                TextColumn::make('annual_price')->formatStateUsing(fn ($state, $record) => "{$record->currency} {$state}")->sortable(),
                TextColumn::make('max_users')->placeholder(__('Unlimited')),
                TextColumn::make('max_branches')->placeholder(__('Unlimited')),
                TextColumn::make('trial_days')->suffix(' days'),
                TextColumn::make('module_rows_count')->counts('moduleRows')->label('Optional modules'),
                TextColumn::make('subscriptions_count')->counts('subscriptions')->label('Subscriptions'),
                IconColumn::make('is_active')->boolean(),
                IconColumn::make('is_public')->boolean(),
            ])
            ->filters([
                TernaryFilter::make('is_active'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
