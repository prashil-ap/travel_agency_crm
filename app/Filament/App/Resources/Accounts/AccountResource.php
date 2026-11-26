<?php

namespace App\Filament\App\Resources\Accounts;

use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Filament\App\Resources\Accounts\Pages\ManageAccounts;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class AccountResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Account::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Chart of accounts';

    protected static ?string $slug = 'accounting/accounts';

    public static function requiredModule(): Module
    {
        return Module::Accounting;
    }

    public const SUBTYPES = [
        'cash' => 'Cash', 'bank' => 'Bank', 'receivable' => 'Customer receivables', 'payable' => 'Supplier payables',
        'customer_advance' => 'Customer advances', 'supplier_advance' => 'Supplier advances',
        'tax_input' => 'Tax input', 'tax_output' => 'Tax output', 'cost_of_sales' => 'Cost of sales',
        'retained_earnings' => 'Retained earnings', 'opening_equity' => 'Opening equity',
    ];

    public static function form(Schema $schema): Schema
    {
        $locked = fn (?Account $record) => (bool) $record?->hasPostings();

        return $schema->columns(2)->components([
            TextInput::make('code')->required()->maxLength(20)->alphaDash()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(\App\Domain\Tenancy\TenantContext::class)->id()))
                ->disabled($locked)->helperText(fn (?Account $record) => $record?->hasPostings() ? 'Locked: the account has postings.' : null),
            TextInput::make('name')->required()->maxLength(255),
            Select::make('type')->options(collect(AccountType::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()]))
                ->required()->live()->disabled($locked),
            Select::make('parent_id')->label('Group')
                ->options(fn (Get $get) => Account::where('is_group', true)->when($get('type'), fn ($q, $t) => $q->where('type', $t))
                    ->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])),
            Select::make('subtype')->options(self::SUBTYPES)->placeholder(__('None'))
                ->helperText(__('Used by the Cash/Bank books and sub-ledgers.')),
            Select::make('currency')->options(fn () => Currency::options())->searchable()->placeholder(__('Base currency'))
                ->helperText(__('Only for bank/cash accounts held in a foreign currency.')),
            Toggle::make('is_group')->label('Group (heading only, not postable)')->disabled($locked),
            Toggle::make('is_active')->default(true),
            TextInput::make('description')->maxLength(255)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('parent'))
            ->defaultSort('code')
            ->paginated([50, 100, 'all'])
            ->columns([
                TextColumn::make('code')->searchable()->sortable()->weight(fn (Account $record) => $record->is_group ? 'bold' : null),
                TextColumn::make('name')->searchable()
                    ->formatStateUsing(fn ($state, Account $record) => ($record->parent_id ? '— ' : '').$state)
                    ->weight(fn (Account $record) => $record->is_group ? 'bold' : null),
                TextColumn::make('type')->badge()->formatStateUsing(fn (AccountType $state) => $state->label()),
                TextColumn::make('subtype')->formatStateUsing(fn ($state) => self::SUBTYPES[$state] ?? $state)->placeholder('-')->toggleable(),
                TextColumn::make('balance')->label('Balance')->alignEnd()
                    ->state(fn (Account $record) => $record->is_group ? null : app(LedgerService::class)->balance($record))
                    ->placeholder(''),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')->options(collect(AccountType::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()])),
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([
                Action::make('ledger')->icon('heroicon-o-book-open')->visible(fn (Account $record) => ! $record->is_group)
                    ->url(fn (Account $record) => \App\Filament\App\Pages\AccountLedgerPage::getUrl(['account' => $record->id])),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAccounts::route('/')];
    }
}
