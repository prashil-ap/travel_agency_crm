<?php

namespace App\Filament\App\Resources\Hotels\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Hotels\HotelResource;

class ListHotels extends ListRecords
{
    protected static string $resource = HotelResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
