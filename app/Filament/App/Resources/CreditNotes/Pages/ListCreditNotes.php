<?php

namespace App\Filament\App\Resources\CreditNotes\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\CreditNotes\CreditNoteResource;

class ListCreditNotes extends ListRecords
{
    protected static string $resource = CreditNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
