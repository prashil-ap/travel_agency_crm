<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\BooksService;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

class GeneralLedgerPage extends BookPage
{
    protected string $view = 'filament.app.pages.books.general-ledger';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?int $navigationSort = 14;

    protected static ?string $title = 'General Ledger';

    protected static ?string $slug = 'books/general-ledger';

    protected function filterFields(): array
    {
        return [
            Select::make('account_ids')->label('Accounts')->multiple()->searchable()->columnSpan(3)->placeholder(__('All accounts with activity'))
                ->options(fn () => Account::where('is_group', false)->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])),
        ];
    }

    protected function build(array $f): array
    {
        return ['sections' => app(BooksService::class)->generalLedger($f['from'], $f['to'], $f['account_ids'] ?? null)];
    }
}
