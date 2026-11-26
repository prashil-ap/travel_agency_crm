<?php

namespace App\Filament\App\Resources\Transfers;

use App\Domain\Modules\Module;
use App\Filament\App\Support\Services\ServiceBookingResource;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

class TransferResource extends ServiceBookingResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Transfers';

    protected static ?string $slug = 'transfers';

    public static function module(): Module
    {
        return Module::Transport;
    }

    public static function dateLabels(): array
    {
        return ['Service date', 'End date (optional)'];
    }

    public static function detailFields(): array
    {
        return [
            TextInput::make('pickup_location')->required()->maxLength(255),
            TextInput::make('dropoff_location')->required()->maxLength(255),
            DateTimePicker::make('pickup_at')->label('Pickup (local time)')->required()->seconds(false),
            TextInput::make('vehicle_type')->maxLength(60)->placeholder(__('Sedan, SUV, Van, Coach')),
            TextInput::make('passengers')->integer()->minValue(1)->default(1)->required(),
            TextInput::make('driver_details')->maxLength(255),
        ];
    }

    public static function detailEntries(): array
    {
        return [
            TextEntry::make('transfer.pickup_location')->label('From'),
            TextEntry::make('transfer.dropoff_location')->label('To'),
            TextEntry::make('transfer.pickup_at')->label('Pickup')->dateTime(),
            TextEntry::make('transfer.vehicle_type')->label('Vehicle')->placeholder('-'),
            TextEntry::make('transfer.passengers')->label('Passengers'),
            TextEntry::make('transfer.driver_details')->label('Driver')->placeholder('-'),
        ];
    }

    public static function detailColumns(): array
    {
        return [
            TextColumn::make('transfer.pickup_location')->label('From')->limit(20),
            TextColumn::make('transfer.dropoff_location')->label('To')->limit(20),
            TextColumn::make('transfer.pickup_at')->label('Pickup')->dateTime(),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTransfers::route('/'),
            'create' => Pages\CreateTransfer::route('/create'),
            'view' => Pages\ViewTransfer::route('/{record}'),
            'edit' => Pages\EditTransfer::route('/{record}/edit'),
        ];
    }
}
