<?php

namespace App\Filament\App\Resources\Invoices\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Invoices\InvoiceResource;

class ListInvoices extends ListRecords
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
