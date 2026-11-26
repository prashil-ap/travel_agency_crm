<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Accounting\Services\BooksService;
use App\Domain\Parties\Models\Customer;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

/** Ledger-based customer account (receivable lines tagged with the customer). */
class CustomerLedgerPage extends BookPage
{
    protected string $view = 'filament.app.pages.books.party-ledger';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static ?int $navigationSort = 15;

    protected static ?string $title = 'Customer Ledger';

    protected static ?string $slug = 'books/customer-ledger';

    protected function defaults(): array
    {
        return ['party_id' => request()->integer('customer') ?: null, 'from' => now()->startOfYear()->toDateString()];
    }

    protected function runOnMount(): bool
    {
        return (bool) $this->data['party_id'];
    }

    protected function partyModel(): string
    {
        return Customer::class;
    }

    protected function filterFields(): array
    {
        $model = $this->partyModel();

        return [
            Select::make('party_id')->label(class_basename($model))->required()->searchable()->columnSpan(3)
                ->getSearchResultsUsing(fn (string $search) => $model::where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                    ->limit(20)->get()->mapWithKeys(fn ($p) => [$p->id => "{$p->name} ({$p->code})"]))
                ->getOptionLabelUsing(fn ($value) => ($p = $model::withTrashed()->find($value)) ? "{$p->name} ({$p->code})" : null),
        ];
    }

    protected function build(array $f): array
    {
        $model = $this->partyModel();

        return app(BooksService::class)->partyLedger($model::withTrashed()->findOrFail($f['party_id']), $f['from'], $f['to']);
    }
}
