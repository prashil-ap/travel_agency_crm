<?php

namespace App\Filament\App\Resources\Tours\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Tours\TourResource;

class ListTours extends ListRecords
{
    protected static string $resource = TourResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
