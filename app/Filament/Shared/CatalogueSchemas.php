<?php

namespace App\Filament\Shared;

use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Filament\App\Support\Countries;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Database\Eloquent\Model;

/** Form/table definitions shared by the platform and tenant airline/airport screens. */
final class CatalogueSchemas
{
    /** Code must be unique among the records visible to the current user (platform + own custom). */
    private static function uniqueVisible(string $modelClass, string $column): Closure
    {
        return fn (?Model $record) => function (string $attribute, $value, Closure $fail) use ($modelClass, $column, $record) {
            if (! $value) {
                return;
            }
            $exists = $modelClass::query()->where($column, strtoupper($value))
                ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists();
            if ($exists) {
                $fail("Another record already uses this {$column}.");
            }
        };
    }

    public static function airlineForm(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('iata_code')->label('IATA code')->length(2)->alphaNum()
                ->rule(self::uniqueVisible(Airline::class, 'iata_code')),
            TextInput::make('icao_code')->label('ICAO code')->length(3)->alpha()
                ->rule(self::uniqueVisible(Airline::class, 'icao_code')),
            Select::make('country')->options(Countries::options())->searchable(),
            Toggle::make('is_active')->label('Active')->default(true),
        ];
    }

    public static function airportForm(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('iata_code')->label('IATA code')->length(3)->alpha()
                ->rule(self::uniqueVisible(Airport::class, 'iata_code')),
            TextInput::make('icao_code')->label('ICAO code')->length(4)->alpha(),
            TextInput::make('city')->required()->maxLength(120),
            Select::make('country')->options(Countries::options())->searchable()->required(),
            Select::make('timezone')->options(array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                ->searchable()->required()->in(timezone_identifiers_list()),
            Toggle::make('is_active')->label('Active')->default(true),
        ];
    }

    public static function airlineColumns(bool $showOwner): array
    {
        return array_values(array_filter([
            TextColumn::make('iata_code')->label('IATA')->searchable()->sortable()->weight('bold'),
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('icao_code')->label('ICAO')->searchable()->placeholder('-'),
            TextColumn::make('country')->formatStateUsing(fn ($state) => Countries::name($state))->placeholder('-'),
            $showOwner ? self::ownerColumn() : null,
            IconColumn::make('is_active')->label('Active')->boolean(),
        ]));
    }

    public static function airportColumns(bool $showOwner): array
    {
        return array_values(array_filter([
            TextColumn::make('iata_code')->label('IATA')->searchable()->sortable()->weight('bold'),
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('city')->searchable()->sortable(),
            TextColumn::make('country')->formatStateUsing(fn ($state) => Countries::name($state)),
            TextColumn::make('timezone')->toggleable(isToggledHiddenByDefault: true),
            $showOwner ? self::ownerColumn() : null,
            IconColumn::make('is_active')->label('Active')->boolean(),
        ]));
    }

    public static function filters(bool $showOwner): array
    {
        return array_values(array_filter([
            TernaryFilter::make('is_active')->label('Active'),
            $showOwner ? TernaryFilter::make('custom')->label('Source')
                ->trueLabel('Our custom records')->falseLabel('Platform records')
                ->queries(true: fn ($query) => $query->whereNotNull('tenant_id'), false: fn ($query) => $query->whereNull('tenant_id')) : null,
        ]));
    }

    private static function ownerColumn(): TextColumn
    {
        return TextColumn::make('source')->badge()
            ->state(fn (Model $record) => $record->isGlobal() ? 'Platform' : 'Custom')
            ->color(fn (string $state) => $state === 'Custom' ? 'info' : 'gray');
    }
}
