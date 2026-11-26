<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Services\BooksService;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

/** All vouchers in debit/credit form; defaults to journal-type vouchers. */
class JournalBookPage extends BookPage
{
    protected string $view = 'filament.app.pages.books.day-book';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 13;

    protected static ?string $title = 'Journal Book';

    protected static ?string $slug = 'books/journal-book';

    protected function defaults(): array
    {
        return ['voucher_type' => VoucherType::Journal->value];
    }

    protected function filterFields(): array
    {
        return [
            Select::make('voucher_type')->label('Voucher type')->placeholder(__('All (including generated entries)'))
                ->options(collect(VoucherType::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()])),
        ];
    }

    protected function build(array $f): array
    {
        return app(BooksService::class)->journalBook($f['from'], $f['to'], $f['voucher_type'] ?? null);
    }
}
