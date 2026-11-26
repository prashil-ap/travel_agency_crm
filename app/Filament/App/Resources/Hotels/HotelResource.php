<?php

namespace App\Filament\App\Resources\Hotels;

use App\Domain\Modules\Module;
use App\Filament\App\Resources\Hotels\Pages;
use App\Filament\App\Support\Countries;
use App\Filament\App\Support\Services\ServiceBookingResource;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

class HotelResource extends ServiceBookingResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Hotels';

    protected static ?string $slug = 'hotels';

    public const BOARD = ['RO' => 'Room only', 'BB' => 'Bed & breakfast', 'HB' => 'Half board', 'FB' => 'Full board', 'AI' => 'All inclusive'];

    public static function module(): Module
    {
        return Module::Hotels;
    }

    public static function dateLabels(): array
    {
        return ['Check-in', 'Check-out'];
    }

    public static function detailFields(): array
    {
        return [
            TextInput::make('hotel_name')->required()->maxLength(255),
            TextInput::make('city')->required()->maxLength(120),
            Select::make('country')->options(Countries::options())->searchable(),
            TextInput::make('rooms')->integer()->minValue(1)->default(1)->required(),
            TextInput::make('room_type')->maxLength(100),
            Select::make('board_basis')->options(fn () => array_map('__', self::BOARD)),
            TextInput::make('adults')->integer()->minValue(1)->default(1)->required(),
            TextInput::make('children')->integer()->minValue(0)->default(0),
            TextInput::make('confirmation_number')->label('Hotel confirmation no.')->maxLength(60),
        ];
    }

    public static function detailEntries(): array
    {
        return [
            TextEntry::make('hotelStay.hotel_name')->label('Hotel'),
            TextEntry::make('hotelStay.city')->label('City')
                ->formatStateUsing(fn ($state, $record) => trim($state.', '.Countries::name($record->hotelStay?->country), ', ')),
            TextEntry::make('nights')->state(fn ($record) => $record->end_date ? $record->service_date->diffInDays($record->end_date).' nights' : '-'),
            TextEntry::make('hotelStay.rooms')->label('Rooms'),
            TextEntry::make('hotelStay.room_type')->label('Room type')->placeholder('-'),
            TextEntry::make('hotelStay.board_basis')->label('Board')->formatStateUsing(fn ($state) => isset(self::BOARD[$state]) ? __(self::BOARD[$state]) : $state)->placeholder('-'),
            TextEntry::make('hotelStay.adults')->label('Adults'),
            TextEntry::make('hotelStay.children')->label('Children'),
            TextEntry::make('hotelStay.confirmation_number')->label('Confirmation no.')->placeholder('-')->copyable(),
        ];
    }

    public static function detailColumns(): array
    {
        return [
            TextColumn::make('hotelStay.hotel_name')->label('Hotel')->searchable()->limit(25),
            TextColumn::make('hotelStay.city')->label('City'),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHotels::route('/'),
            'create' => Pages\CreateHotel::route('/create'),
            'view' => Pages\ViewHotel::route('/{record}'),
            'edit' => Pages\EditHotel::route('/{record}/edit'),
        ];
    }
}
