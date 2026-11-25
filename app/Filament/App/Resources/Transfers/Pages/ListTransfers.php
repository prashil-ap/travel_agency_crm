<?php

namespace App\Filament\App\Resources\Transfers\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Transfers\TransferResource;

class ListTransfers extends ListRecords
{
    protected static string $resource = TransferResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
