<?php

namespace App\Filament\App\Resources\DebitNotes;

use App\Domain\Billing\Enums\DocumentType;
use App\Filament\App\Support\Billing\SalesDocumentResource;
use Filament\Support\Icons\Heroicon;

class DebitNoteResource extends SalesDocumentResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPlusCircle;

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Debit notes';

    protected static ?string $slug = 'debit-notes';

    public static function documentType(): DocumentType
    {
        return DocumentType::DebitNote;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDebitNotes::route('/'),
            'create' => Pages\CreateDebitNote::route('/create'),
            'view' => Pages\ViewDebitNote::route('/{record}'),
            'edit' => Pages\EditDebitNote::route('/{record}/edit'),
        ];
    }
}
