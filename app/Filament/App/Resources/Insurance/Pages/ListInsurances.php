<?php

namespace App\Filament\App\Resources\Insurance\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Insurance\InsuranceResource;

class ListInsurances extends ListRecords
{
    protected static string $resource = InsuranceResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
