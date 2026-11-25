<?php

namespace App\Filament\App\Resources\Quotations;

use App\Domain\Billing\Enums\DocumentType;
use App\Filament\App\Support\Billing\SalesDocumentResource;
use Filament\Support\Icons\Heroicon;

class QuotationResource extends SalesDocumentResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Quotations';

    protected static ?string $slug = 'quotations';

    public static function documentType(): DocumentType
    {
        return DocumentType::Quotation;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListQuotations::route('/'),
            'create' => Pages\CreateQuotation::route('/create'),
            'view' => Pages\ViewQuotation::route('/{record}'),
            'edit' => Pages\EditQuotation::route('/{record}/edit'),
        ];
    }
}
