<?php

namespace App\Filament\App\Resources\Quotations\Pages;

use App\Filament\App\Support\Billing\CreateSalesDocument;
use App\Filament\App\Resources\Quotations\QuotationResource;

class CreateQuotation extends CreateSalesDocument
{
    protected static string $resource = QuotationResource::class;
}
