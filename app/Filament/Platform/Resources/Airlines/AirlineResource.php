<?php

namespace App\Filament\Platform\Resources\Airlines;

use App\Domain\MasterData\Models\Airline;
use App\Filament\Platform\Resources\Airlines\Pages\ManageAirlines;
use App\Filament\Shared\CatalogueSchemas;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** Shared platform catalogue (no tenant context: only platform records are visible). */
class AirlineResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = Airline::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Reference data';

    protected static ?int $navigationSort = 10;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CatalogueSchemas::airlineForm());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('iata_code')
            ->columns(CatalogueSchemas::airlineColumns(showOwner: false))
            ->filters(CatalogueSchemas::filters(showOwner: false))
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAirlines::route('/')];
    }
}
