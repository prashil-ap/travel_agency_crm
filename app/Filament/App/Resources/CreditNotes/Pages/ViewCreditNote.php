<?php

namespace App\Filament\App\Resources\CreditNotes\Pages;

use App\Filament\App\Support\Billing\ViewSalesDocument;
use App\Filament\App\Resources\CreditNotes\CreditNoteResource;

class ViewCreditNote extends ViewSalesDocument
{
    protected static string $resource = CreditNoteResource::class;
}
