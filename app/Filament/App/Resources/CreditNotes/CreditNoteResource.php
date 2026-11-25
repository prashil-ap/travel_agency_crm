<?php

namespace App\Filament\App\Resources\CreditNotes;

use App\Domain\Billing\Enums\DocumentType;
use App\Filament\App\Support\Billing\SalesDocumentResource;
use Filament\Support\Icons\Heroicon;

class CreditNoteResource extends SalesDocumentResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Credit notes';

    protected static ?string $slug = 'credit-notes';

    public static function documentType(): DocumentType
    {
        return DocumentType::CreditNote;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCreditNotes::route('/'),
            'create' => Pages\CreateCreditNote::route('/create'),
            'view' => Pages\ViewCreditNote::route('/{record}'),
            'edit' => Pages\EditCreditNote::route('/{record}/edit'),
        ];
    }
}
