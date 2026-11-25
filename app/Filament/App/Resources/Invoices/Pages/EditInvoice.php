<?php

namespace App\Filament\App\Resources\Invoices\Pages;

use App\Filament\App\Support\Billing\EditSalesDocument;
use App\Filament\App\Resources\Invoices\InvoiceResource;

class EditInvoice extends EditSalesDocument
{
    protected static string $resource = InvoiceResource::class;
}
