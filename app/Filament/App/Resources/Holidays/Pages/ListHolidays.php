<?php

namespace App\Filament\App\Resources\Holidays\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Holidays\HolidayResource;

class ListHolidays extends ListRecords
{
    protected static string $resource = HolidayResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
