<?php

namespace App\Filament\App\Resources\DebitNotes\Pages;

use App\Filament\App\Support\Billing\ViewSalesDocument;
use App\Filament\App\Resources\DebitNotes\DebitNoteResource;

class ViewDebitNote extends ViewSalesDocument
{
    protected static string $resource = DebitNoteResource::class;
}
