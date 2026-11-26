<?php

namespace App\Filament\App\Resources\Expenses;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Expenses\Enums\ExpensePaymentMethod;
use App\Domain\Expenses\Enums\ExpensePaymentStatus;
use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Expenses\Exceptions\ExpenseRuleViolation;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Staff\Exceptions\SelfApprovalNotAllowed;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Support\DocumentsRelationManager;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ExpenseResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Expense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'number';

    public static function requiredModule(): Module
    {
        return Module::Expenses;
    }

    public static function getNavigationBadge(): ?string
    {
        if (! auth()->user()?->can('expenses.approve')) {
            return null;
        }
        $n = Expense::where('status', ExpenseStatus::PendingVerification)->count();

        return $n ? (string) $n : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /** Run a service call; show rule violations as a notification and halt the action. */
    public static function attempt(callable $callback, string $failTitle = 'Not saved'): mixed
    {
        try {
            return $callback();
        } catch (ExpenseRuleViolation|PostingRejected|MissingExchangeRate|AuthorizationException|SelfApprovalNotAllowed $e) {
            Notification::make()->danger()->title($failTitle)->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    /** @return array<int,string> */
    public static function cashBankOptions(): array
    {
        return Account::whereIn('subtype', ['cash', 'bank'])->where('is_group', false)->where('is_active', true)
            ->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => "{$a->code} · {$a->name}"])->all();
    }

    public static function methodOptions(): array
    {
        return collect(ExpensePaymentMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()])->all();
    }

    public static function supplierSelect(): Select
    {
        return Select::make('supplier_id')->label('Supplier')->searchable()->placeholder(__('Not a supplier'))
            ->getSearchResultsUsing(fn (string $search) => Supplier::where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                ->limit(20)->get()->mapWithKeys(fn ($s) => [$s->id => "{$s->name} ({$s->code})"]))
            ->getOptionLabelUsing(fn ($value) => ($s = Supplier::withTrashed()->find($value)) ? "{$s->name} ({$s->code})" : null)
            ->helperText(__('If set, unpaid amounts go to this supplier\'s payable balance.'));
    }

    private static function method(Get $get): ?ExpensePaymentMethod
    {
        $m = $get('payment_method');

        return $m instanceof ExpensePaymentMethod ? $m : ExpensePaymentMethod::tryFrom((string) $m);
    }

    public static function form(Schema $schema): Schema
    {
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;

        return $schema->columns(3)->components([
            Section::make('Expense')->columnSpan(2)->columns(2)->schema([
                DatePicker::make('expense_date')->required()->default(now())->maxDate(now()),
                Select::make('expense_category_id')->label('Category')->required()->searchable()
                    ->options(fn () => ExpenseCategory::options()),
                TextInput::make('description')->required()->maxLength(500)->columnSpanFull(),
                TextInput::make('paid_to')->label('Paid to')->maxLength(255)->placeholder(__('e.g. Landlord, Omantel')),
                static::supplierSelect(),
                TextInput::make('reference')->maxLength(60)->placeholder(__('Bill / invoice no.')),
                Textarea::make('notes')->rows(2)->columnSpanFull(),
            ]),
            Section::make('Amount & payment')->columnSpan(1)->schema([
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable(),
                TextInput::make('amount')->label('Amount (before tax)')->required()->numeric()->minValue(0.001)->step('0.001'),
                Select::make('tax_rate_id')->label('VAT')->placeholder(__('No VAT'))
                    ->options(fn () => TaxRate::where('is_active', true)->get()->mapWithKeys(fn ($t) => [$t->id => $t->label()])),
                Select::make('payment_method')->options(static::methodOptions())->default('bank')->required()->live(),
                Select::make('paid_from_account_id')->label('Paid from')->options(fn () => static::cashBankOptions())
                    ->visible(fn (Get $get) => static::method($get)?->paysNow() ?? true)
                    ->required(fn (Get $get) => static::method($get)?->paysNow() ?? true),
                TextInput::make('paid_at_entry')->label('Amount paid now (incl. VAT)')->numeric()->minValue(0.001)->step('0.001')
                    ->visible(fn (Get $get) => static::method($get) === ExpensePaymentMethod::Partial)
                    ->required(fn (Get $get) => static::method($get) === ExpensePaymentMethod::Partial),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn ($state, Expense $record) => "{$record->currency} {$state}";

        return $schema->columns(3)->components([
            Section::make()->columnSpan(2)->columns(3)->schema([
                TextEntry::make('number')->state(fn (Expense $record) => $record->displayNumber())->weight('bold'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (ExpenseStatus $state) => $state->label())->color(fn (ExpenseStatus $state) => $state->tone()),
                TextEntry::make('payment_status')->label('Payment')->badge()->formatStateUsing(fn (ExpensePaymentStatus $state) => $state->label())->color(fn (ExpensePaymentStatus $state) => $state->tone()),
                TextEntry::make('expense_date')->date(),
                TextEntry::make('category')->state(fn (Expense $record) => $record->category?->fullName()),
                TextEntry::make('payment_method')->label('Method')->formatStateUsing(fn (ExpensePaymentMethod $state) => $state->label()),
                TextEntry::make('description')->columnSpanFull(),
                TextEntry::make('paid_to')->placeholder('-'),
                TextEntry::make('supplier.name')->label('Supplier')->placeholder('-'),
                TextEntry::make('reference')->placeholder('-'),
                TextEntry::make('creator.name')->label('Created by')->placeholder(__('System')),
                TextEntry::make('verifier.name')->label('Verified by')->placeholder('-'),
                TextEntry::make('journalEntry.number')->label('Journal entry')->placeholder(__('Not posted')),
                TextEntry::make('rejection_reason')->color('danger')->columnSpanFull()->visible(fn (Expense $record) => $record->status === ExpenseStatus::Rejected),
                TextEntry::make('void_reason')->color('danger')->columnSpanFull()->visible(fn (Expense $record) => $record->status === ExpenseStatus::Void),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Amount')->columnSpan(1)->schema([
                TextEntry::make('amount')->label('Net')->formatStateUsing($money),
                TextEntry::make('tax_amount')->label('VAT')->formatStateUsing($money),
                TextEntry::make('total')->formatStateUsing($money)->weight('bold'),
                TextEntry::make('total_base')->label('Total (base)')->visible(fn (Expense $record) => $record->currency !== app(TenantContext::class)->get()?->base_currency),
                TextEntry::make('paid')->label('Paid')->state(fn (Expense $record) => "{$record->currency} {$record->paidTotal()}"),
                TextEntry::make('due')->label('Balance due')->state(fn (Expense $record) => "{$record->currency} {$record->balanceDue()}")->color('danger'),
                TextEntry::make('paidFrom.name')->label('Paid from')->placeholder('-'),
            ]),
            Section::make('Later payments')->columnSpanFull()->visible(fn (Expense $record) => $record->payments->isNotEmpty())->schema([
                RepeatableEntry::make('payments')->hiddenLabel()->columns(4)->schema([
                    TextEntry::make('payment_date')->date(),
                    TextEntry::make('account.name')->label('From'),
                    TextEntry::make('amount'),
                    TextEntry::make('journalEntry.number')->label('Entry'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category.parent', 'supplier', 'payments']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->state(fn (Expense $record) => $record->displayNumber())->searchable()->weight('bold'),
                TextColumn::make('expense_date')->date()->sortable(),
                TextColumn::make('category.name')->label('Category')->description(fn (Expense $record) => $record->category?->parent?->name),
                TextColumn::make('description')->searchable()->limit(35),
                TextColumn::make('paid_to')->label('Paid to')->state(fn (Expense $record) => $record->paid_to ?: $record->supplier?->name)->placeholder('-')->toggleable(),
                TextColumn::make('total')->formatStateUsing(fn ($state, Expense $record) => "{$record->currency} {$state}")->alignEnd(),
                TextColumn::make('payment_status')->label('Payment')->badge()->formatStateUsing(fn (ExpensePaymentStatus $state) => $state->label())->color(fn (ExpensePaymentStatus $state) => $state->tone()),
                TextColumn::make('status')->badge()->formatStateUsing(fn (ExpenseStatus $state) => $state->label())->color(fn (ExpenseStatus $state) => $state->tone()),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(ExpenseStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                SelectFilter::make('payment_status')->label('Payment')->options(collect(ExpensePaymentStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                SelectFilter::make('expense_category_id')->label('Category')->options(fn () => ExpenseCategory::options()),
                Filter::make('expense_date')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($query, $d) => $query->whereDate('expense_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($query, $d) => $query->whereDate('expense_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListExpenses::route('/'),
            'create' => Pages\CreateExpense::route('/create'),
            'view' => Pages\ViewExpense::route('/{record}'),
            'edit' => Pages\EditExpense::route('/{record}/edit'),
        ];
    }
}
