<?php

namespace App\Filament\App\Resources\Airlines;

use App\Domain\MasterData\Models\Airline;
use App\Filament\App\Resources\Airlines\Pages\ManageAirlines;
use App\Filament\Shared\CatalogueSchemas;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class AirlineResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = Airline::class;

    /** Shows platform + own custom records (SharedCatalogue scope); never auto-attach to tenant. */
    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 12;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CatalogueSchemas::airlineForm());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('iata_code')
            ->columns(CatalogueSchemas::airlineColumns(showOwner: true))
            ->filters(CatalogueSchemas::filters(showOwner: true))
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAirlines::route('/')];
    }
}
