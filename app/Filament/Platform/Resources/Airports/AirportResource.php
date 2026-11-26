<?php

namespace App\Filament\Platform\Resources\Airports;

use App\Domain\MasterData\Models\Airport;
use App\Filament\Platform\Resources\Airports\Pages\ManageAirports;
use App\Filament\Shared\CatalogueSchemas;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** Shared platform catalogue (no tenant context: only platform records are visible). */
class AirportResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = Airport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Reference data';

    protected static ?int $navigationSort = 11;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CatalogueSchemas::airportForm());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('iata_code')
            ->columns(CatalogueSchemas::airportColumns(showOwner: false))
            ->filters(CatalogueSchemas::filters(showOwner: false))
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAirports::route('/')];
    }
}
