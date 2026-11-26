<?php

namespace App\Filament\App\Resources\SupplierBills\Pages;

use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSupplierBills extends ListRecords
{
    protected static string $resource = SupplierBillResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New bill')];
    }
}
