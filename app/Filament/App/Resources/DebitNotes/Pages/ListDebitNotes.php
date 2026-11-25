<?php

namespace App\Filament\App\Resources\DebitNotes\Pages;

use Filament\Resources\Pages\ListRecords;
use App\Filament\App\Resources\DebitNotes\DebitNoteResource;

class ListDebitNotes extends ListRecords
{
    protected static string $resource = DebitNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\CreateAction::make()];
    }
}
