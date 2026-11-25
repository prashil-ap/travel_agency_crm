<?php

namespace App\Filament\App\Resources\DebitNotes\Pages;

use App\Filament\App\Support\Billing\EditSalesDocument;
use App\Filament\App\Resources\DebitNotes\DebitNoteResource;

class EditDebitNote extends EditSalesDocument
{
    protected static string $resource = DebitNoteResource::class;
}
