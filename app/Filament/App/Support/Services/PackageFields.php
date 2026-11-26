<?php

namespace App\Filament\App\Support\Services;

use App\Filament\App\Support\Countries;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;

/** Shared fields for tour and holiday packages. */
final class PackageFields
{
    public static function fields(): array
    {
        return [
            TextInput::make('package_name')->required()->maxLength(255),
            TextInput::make('destination')->required()->maxLength(255),
            Select::make('country')->options(Countries::options())->searchable(),
            TextInput::make('adults')->integer()->minValue(1)->default(1)->required(),
            TextInput::make('children')->integer()->minValue(0)->default(0),
            Textarea::make('inclusions')->rows(3)->columnSpanFull()->placeholder(__('Hotel, transfers, sightseeing, meals...')),
            Textarea::make('itinerary')->rows(5)->columnSpanFull(),
        ];
    }

    public static function entries(): array
    {
        return [
            TextEntry::make('package.package_name')->label('Package'),
            TextEntry::make('package.destination')->label('Destination')
                ->formatStateUsing(fn ($state, $record) => trim($state.', '.Countries::name($record->package?->country), ', ')),
            TextEntry::make('package.adults')->label('Adults'),
            TextEntry::make('package.children')->label('Children'),
            TextEntry::make('package.inclusions')->label('Inclusions')->placeholder('-')->columnSpanFull(),
            TextEntry::make('package.itinerary')->label('Itinerary')->placeholder('-')->columnSpanFull(),
        ];
    }

    public static function columns(): array
    {
        return [
            TextColumn::make('package.package_name')->label('Package')->searchable()->limit(25),
            TextColumn::make('package.destination')->label('Destination'),
        ];
    }
}
