<?php

namespace App\Filament\App\Resources\CreditNotes\Pages;

use App\Filament\App\Support\Billing\CreateSalesDocument;
use App\Filament\App\Resources\CreditNotes\CreditNoteResource;

class CreateCreditNote extends CreateSalesDocument
{
    protected static string $resource = CreditNoteResource::class;
}
