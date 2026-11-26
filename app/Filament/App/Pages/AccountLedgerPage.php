<?php

namespace App\Filament\App\Pages;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** General-ledger view of one account (Phase 11 adds the dedicated Day/Cash/Bank books). */
class AccountLedgerPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.account-ledger';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentMagnifyingGlass;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 21;

    protected static ?string $title = 'Account ledger';

    protected static ?string $slug = 'accounting/ledger';

    public ?array $data = [];

    public ?array $ledger = null;

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Accounting) && (bool) auth()->user()?->can('accounting.view');
    }

    public function mount(): void
    {
        $this->form->fill([
            'account_id' => request()->integer('account') ?: null,
            'from' => request()->date('from')?->toDateString() ?? now()->startOfYear()->toDateString(),
            'to' => request()->date('to')?->toDateString() ?? now()->toDateString(),
        ]);
        if ($this->data['account_id']) {
            $this->run();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(4)->schema([
                Select::make('account_id')->label('Account')->required()->searchable()->columnSpan(2)
                    ->options(fn () => Account::where('is_group', false)->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])),
                DatePicker::make('from')->required(),
                DatePicker::make('to')->required()->afterOrEqual('from'),
            ]),
        ]);
    }

    public function run(): void
    {
        $d = $this->form->getState();
        $account = Account::findOrFail($d['account_id']);
        $this->ledger = app(LedgerService::class)->accountLedger($account, $d['from'], $d['to'])
            + ['account' => $account->label(), 'normal' => $account->type->isDebitNormal() ? 'debit' : 'credit'];
    }
}
