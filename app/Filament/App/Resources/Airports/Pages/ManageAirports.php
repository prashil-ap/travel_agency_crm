<?php

namespace App\Filament\App\Resources\Airports\Pages;

use App\Filament\App\Resources\Airports\AirportResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAirports extends ManageRecords
{
    protected static string $resource = AirportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add custom airport')];
    }
}
