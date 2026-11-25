<?php

namespace App\Filament\App\Resources\DebitNotes\Pages;

use App\Filament\App\Support\Billing\CreateSalesDocument;
use App\Filament\App\Resources\DebitNotes\DebitNoteResource;

class CreateDebitNote extends CreateSalesDocument
{
    protected static string $resource = DebitNoteResource::class;
}
