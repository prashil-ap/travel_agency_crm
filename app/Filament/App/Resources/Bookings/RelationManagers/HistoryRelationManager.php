<?php

namespace App\Filament\App\Resources\Bookings\RelationManagers;

use App\Domain\Flights\Enums\TicketEventType;
use App\Domain\Flights\Models\TicketEvent;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Read-only, append-only history of every ticket operation with its charges and refunds. */
class HistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'events';

    protected static ?string $title = 'History';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $amount = fn (string $col) => fn ($state, TicketEvent $record) => (float) $state ? "{$record->currency} {$state}" : null;

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['ticket', 'user']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->dateTime(),
                TextColumn::make('type')->badge()->formatStateUsing(fn (TicketEventType $state) => $state->label()),
                TextColumn::make('ticket.ticket_number')->label('Ticket')->placeholder('-'),
                TextColumn::make('supplier_charge')->label('Supplier charge')->formatStateUsing($amount('supplier_charge'))->placeholder('-'),
                TextColumn::make('customer_charge')->label('Customer charge')->formatStateUsing($amount('customer_charge'))->placeholder('-'),
                TextColumn::make('supplier_refund')->label('Supplier refund')->formatStateUsing($amount('supplier_refund'))->placeholder('-'),
                TextColumn::make('customer_refund')->label('Customer refund')->formatStateUsing($amount('customer_refund'))->placeholder('-'),
                TextColumn::make('reason')->limit(40)->tooltip(fn (TicketEvent $record) => $record->reason)->placeholder('-'),
                TextColumn::make('user.name')->label('By')->placeholder(__('System')),
            ]);
    }
}
