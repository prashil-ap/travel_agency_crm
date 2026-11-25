<?php

namespace App\Filament\App\Resources\Invoices;

use App\Domain\Billing\Enums\DocumentType;
use App\Filament\App\Support\Billing\SalesDocumentResource;
use Filament\Support\Icons\Heroicon;

class InvoiceResource extends SalesDocumentResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCurrencyDollar;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Invoices';

    protected static ?string $slug = 'invoices';

    public static function documentType(): DocumentType
    {
        return DocumentType::Invoice;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'view' => Pages\ViewInvoice::route('/{record}'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }
}
