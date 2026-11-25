<?php

namespace App\Filament\App\Resources\Invoices\Pages;

use App\Filament\App\Support\Billing\CreateSalesDocument;
use App\Filament\App\Resources\Invoices\InvoiceResource;

class CreateInvoice extends CreateSalesDocument
{
    protected static string $resource = InvoiceResource::class;
}
