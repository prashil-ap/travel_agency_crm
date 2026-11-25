<?php

namespace App\Filament\App\Resources\Invoices\Pages;

use App\Filament\App\Support\Billing\ViewSalesDocument;
use App\Filament\App\Resources\Invoices\InvoiceResource;

class ViewInvoice extends ViewSalesDocument
{
    protected static string $resource = InvoiceResource::class;
}
