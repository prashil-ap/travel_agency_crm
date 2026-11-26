<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Models\Supplier;
use Filament\Support\Icons\Heroicon;

/** Ledger-based supplier account (payable lines tagged with the supplier). */
class SupplierLedgerPage extends CustomerLedgerPage
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 16;

    protected static ?string $title = 'Supplier Ledger';

    protected static ?string $slug = 'books/supplier-ledger';

    public static function canAccess(): bool
    {
        return parent::canAccess() && app(ModuleAccess::class)->enabled(Module::Suppliers);
    }

    protected function defaults(): array
    {
        return ['party_id' => request()->integer('supplier') ?: null, 'from' => now()->startOfYear()->toDateString()];
    }

    protected function partyModel(): string
    {
        return Supplier::class;
    }
}
