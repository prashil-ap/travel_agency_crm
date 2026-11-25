<?php

namespace App\Filament\App\Resources\Quotations\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\Quotations\QuotationResource;

class ListQuotations extends ListRecords
{
    protected static string $resource = QuotationResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
