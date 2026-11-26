<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\BooksService;
use App\Domain\Accounting\Services\CashBankVoucherService;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use UnitEnum;

/** Record cash/bank receipts, payments and transfers (contra). */
class CashBankEntryPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.books.cash-bank-entry';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Cash & bank entry';

    protected static ?string $slug = 'books/cash-bank-entry';

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Accounting) && (bool) auth()->user()?->can('accounting.cash');
    }

    public function recent()
    {
        return JournalEntry::whereIn('voucher_type', ['receipt', 'payment', 'contra'])->latest('id')->limit(15)->get();
    }

    private static function cashBankOptions(): array
    {
        return BooksService::cashBankAccounts('cash')->merge(BooksService::cashBankAccounts('bank'))
            ->mapWithKeys(fn ($a) => [$a->id => $a->label()])->all();
    }

    private static function splitRepeater(string $label): Repeater
    {
        return Repeater::make('splits')->label($label)->minItems(1)->defaultItems(1)->columns(12)->schema([
            Select::make('account_id')->label('Account')->required()->searchable()->options(fn () => JournalEntryResource::accountOptions())->columnSpan(4),
            TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001')->columnSpan(2),
            Select::make('party')->label('Customer / supplier')->searchable()->columnSpan(3)
                // Filament injects closure arguments by NAME: they must be $search / $value.
                ->getSearchResultsUsing(fn (string $search) => JournalEntryResource::partySearch($search))
                ->getOptionLabelUsing(fn ($value) => JournalEntryResource::partyLabel($value)),
            TextInput::make('description')->maxLength(500)->columnSpan(3),
        ]);
    }

    private function post(callable $fn): void
    {
        try {
            $e = $fn();
            $e instanceof \App\Domain\Accounting\Models\PostingRequest
                ? Notification::make()->success()->title(__('Sent for verification'))->body(__('An accountant other than you must approve it before it reaches the books.'))->send()
                : Notification::make()->success()->title("Posted {$e->number}")->send();
        } catch (PostingRejected|AuthorizationException $e) {
            Notification::make()->danger()->title(__('Not posted'))->body(__($e->getMessage()))->send();
        }
    }

    protected function getHeaderActions(): array
    {
        $common = fn (string $label) => [
            Select::make('account_id')->label($label)->required()->options(fn () => self::cashBankOptions()),
            DatePicker::make('date')->required()->default(now()),
            TextInput::make('narration')->required()->maxLength(500),
        ];

        return [
            Action::make('receipt')->label('Receipt')->icon('heroicon-o-arrow-down-circle')->color('success')->modalWidth('6xl')
                ->schema([...$common('Received into'), self::splitRepeater('Received for (credit)')])
                ->action(fn (array $data) => $this->post(fn () => app(CashBankVoucherService::class)->receipt((int) $data['account_id'], $data['date'], $data['narration'], array_values($data['splits'])))),
            Action::make('payment')->label('Payment')->icon('heroicon-o-arrow-up-circle')->color('danger')->modalWidth('6xl')
                ->schema([...$common('Paid from'), self::splitRepeater('Paid for (debit)')])
                ->action(fn (array $data) => $this->post(fn () => app(CashBankVoucherService::class)->payment((int) $data['account_id'], $data['date'], $data['narration'], array_values($data['splits'])))),
            Action::make('contra')->label('Transfer / deposit')->icon('heroicon-o-arrows-right-left')->color('gray')
                ->schema([
                    Select::make('from')->label('From')->required()->options(fn () => self::cashBankOptions()),
                    Select::make('to')->label('To')->required()->different('from')->options(fn () => self::cashBankOptions()),
                    TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001'),
                    DatePicker::make('date')->required()->default(now()),
                    TextInput::make('narration')->required()->maxLength(500)->default('Cash deposited to bank'),
                ])
                ->action(fn (array $data) => $this->post(fn () => app(CashBankVoucherService::class)->contra((int) $data['from'], (int) $data['to'], (string) $data['amount'], $data['date'], $data['narration']))),
        ];
    }
}
