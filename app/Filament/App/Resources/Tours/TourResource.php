<?php

namespace App\Filament\App\Resources\Tours;

use App\Domain\Modules\Module;
use App\Filament\App\Support\Services\PackageFields;
use App\Filament\App\Support\Services\ServiceBookingResource;
use Filament\Support\Icons\Heroicon;

class TourResource extends ServiceBookingResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedMap;

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Tours';

    protected static ?string $slug = 'tours';

    public static function module(): Module
    {
        return Module::Tours;
    }

    public static function dateLabels(): array
    {
        return ['Start date', 'End date'];
    }

    public static function detailFields(): array
    {
        return PackageFields::fields();
    }

    public static function detailEntries(): array
    {
        return PackageFields::entries();
    }

    public static function detailColumns(): array
    {
        return PackageFields::columns();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTours::route('/'),
            'create' => Pages\CreateTour::route('/create'),
            'view' => Pages\ViewTour::route('/{record}'),
            'edit' => Pages\EditTour::route('/{record}/edit'),
        ];
    }
}
