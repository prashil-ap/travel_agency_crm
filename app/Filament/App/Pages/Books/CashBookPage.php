<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\BooksService;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

class CashBookPage extends BookPage
{
    protected string $view = 'filament.app.pages.books.cash-bank-book';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 11;

    protected static ?string $title = 'Cash Book';

    protected static ?string $slug = 'books/cash-book';

    /** cash | bank */
    protected static string $subtype = 'cash';

    protected function defaults(): array
    {
        return ['account_id' => BooksService::cashBankAccounts(static::$subtype)->first()?->id];
    }

    protected function runOnMount(): bool
    {
        return (bool) $this->data['account_id'];
    }

    protected function filterFields(): array
    {
        return [
            Select::make('account_id')->label(static::$subtype === 'cash' ? 'Cash account' : 'Bank account')->required()->columnSpan(2)
                ->options(fn () => BooksService::cashBankAccounts(static::$subtype)->mapWithKeys(fn ($a) => [$a->id => $a->label().($a->currency ? " ({$a->currency})" : '')])),
        ];
    }

    protected function build(array $f): array
    {
        return app(BooksService::class)->cashBankBook(Account::findOrFail($f['account_id']), $f['from'], $f['to'])
            + ['kind' => static::$subtype];
    }
}
