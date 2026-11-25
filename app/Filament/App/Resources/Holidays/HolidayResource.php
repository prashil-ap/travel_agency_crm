<?php

namespace App\Filament\App\Resources\Holidays;

use App\Domain\Modules\Module;
use App\Filament\App\Support\Services\PackageFields;
use App\Filament\App\Support\Services\ServiceBookingResource;
use Filament\Support\Icons\Heroicon;

class HolidayResource extends ServiceBookingResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedSun;

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Holidays';

    protected static ?string $slug = 'holidays';

    public static function module(): Module
    {
        return Module::Holidays;
    }

    public static function dateLabels(): array
    {
        return ['Departure', 'Return'];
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
            'index' => Pages\ListHolidays::route('/'),
            'create' => Pages\CreateHoliday::route('/create'),
            'view' => Pages\ViewHoliday::route('/{record}'),
            'edit' => Pages\EditHoliday::route('/{record}/edit'),
        ];
    }
}
