<?php

namespace App\Filament\App\Resources\Quotations\Pages;

use App\Filament\App\Support\Billing\ViewSalesDocument;
use App\Filament\App\Resources\Quotations\QuotationResource;

class ViewQuotation extends ViewSalesDocument
{
    protected static string $resource = QuotationResource::class;
}
