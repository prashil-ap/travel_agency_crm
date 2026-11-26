<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\BooksService;
use App\Domain\Tenancy\TenantContext;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

class DayBookPage extends BookPage
{
    protected string $view = 'filament.app.pages.books.day-book';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 10;

    protected static ?string $title = 'Day Book';

    protected static ?string $slug = 'books/day-book';

    protected function filterFields(): array
    {
        return [
            Select::make('voucher_type')->label('Voucher type')->placeholder(__('All'))
                ->options(collect(VoucherType::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()])),
            Select::make('account_id')->label('Account')->placeholder(__('All'))->searchable()
                ->options(fn () => Account::where('is_group', false)->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])),
            Select::make('posted_by')->label('Staff')->placeholder(__('All'))
                ->options(fn () => app(TenantContext::class)->getOrFail()->users()->orderBy('name')->pluck('users.name', 'users.id')),
        ];
    }

    protected function build(array $f): array
    {
        return app(BooksService::class)->dayBook($f['from'], $f['to'], $f);
    }
}
