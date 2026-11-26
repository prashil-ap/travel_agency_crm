<?php

namespace App\Filament\App\Support\Services;

use App\Domain\TravelServices\Models\ServiceBookingEvent;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ServiceHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'History';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $amount = fn ($state, ServiceBookingEvent $record) => (float) $state ? "{$record->currency} {$state}" : null;

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime(),
                TextColumn::make('type')->badge()->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state))),
                TextColumn::make('summary')->state(fn (ServiceBookingEvent $record) => match (true) {
                    isset($record->details['visa_to']) => 'Visa: '.str_replace('_', ' ', $record->details['visa_from']).' → '.str_replace('_', ' ', $record->details['visa_to']),
                    isset($record->details['to']) => 'Status: '.$record->details['from'].' → '.$record->details['to'],
                    isset($record->details['changed']) => 'Changed: '.implode(', ', $record->details['changed']),
                    default => null,
                })->placeholder('-'),
                TextColumn::make('supplier_charge')->label('Supplier charge')->formatStateUsing($amount)->placeholder('-'),
                TextColumn::make('customer_charge')->label('Customer charge')->formatStateUsing($amount)->placeholder('-'),
                TextColumn::make('supplier_refund')->label('Supplier refund')->formatStateUsing($amount)->placeholder('-'),
                TextColumn::make('customer_refund')->label('Customer refund')->formatStateUsing($amount)->placeholder('-'),
                TextColumn::make('reason')->limit(40)->placeholder('-'),
                TextColumn::make('user.name')->label('By')->placeholder(__('System')),
            ]);
    }
}
