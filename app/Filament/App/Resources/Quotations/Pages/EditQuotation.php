<?php

namespace App\Filament\App\Resources\Quotations\Pages;

use App\Filament\App\Support\Billing\EditSalesDocument;
use App\Filament\App\Resources\Quotations\QuotationResource;

class EditQuotation extends EditSalesDocument
{
    protected static string $resource = QuotationResource::class;
}
