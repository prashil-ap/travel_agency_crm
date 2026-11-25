<?php

namespace App\Filament\App\Resources\Visas\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Visas\VisaResource;

class ListVisas extends ListRecords
{
    protected static string $resource = VisaResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
