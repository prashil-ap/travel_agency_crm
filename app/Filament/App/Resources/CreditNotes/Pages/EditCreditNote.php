<?php

namespace App\Filament\App\Resources\CreditNotes\Pages;

use App\Filament\App\Support\Billing\EditSalesDocument;
use App\Filament\App\Resources\CreditNotes\CreditNoteResource;

class EditCreditNote extends EditSalesDocument
{
    protected static string $resource = CreditNoteResource::class;
}
