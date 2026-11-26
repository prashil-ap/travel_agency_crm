<?php

namespace App\Filament\App\Resources\RecurringExpenses;

use App\Domain\Billing\Models\TaxRate;
use App\Domain\Expenses\Enums\ExpensePaymentMethod;
use App\Domain\Expenses\Enums\Frequency;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Expenses\Models\RecurringExpense;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class RecurringExpenseResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = RecurringExpense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 21;

    protected static ?string $navigationLabel = 'Recurring expenses';

    public static function requiredModule(): Module
    {
        return Module::Expenses;
    }

    public static function form(Schema $schema): Schema
    {
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;
        $paysNow = fn (Get $get) => (ExpensePaymentMethod::tryFrom((string) ($get('payment_method') instanceof ExpensePaymentMethod ? $get('payment_method')->value : $get('payment_method'))) ?? ExpensePaymentMethod::Bank)->paysNow();

        return $schema->components([
            Section::make('Schedule')->description(__('A draft expense is created on each run date for someone to review and submit. Nothing is posted automatically.'))
                ->columns(3)->schema([
                    TextInput::make('name')->required()->maxLength(255)->placeholder(__('Office rent')),
                    Select::make('frequency')->options(collect(Frequency::cases())->mapWithKeys(fn ($f) => [$f->value => $f->label()]))->default('monthly')->required(),
                    TextInput::make('day_of_month')->integer()->minValue(1)->maxValue(31)->helperText(__('Monthly/quarterly/yearly. Short months use their last day.')),
                    DatePicker::make('start_date')->required()->default(now()->startOfMonth()->addMonth()),
                    DatePicker::make('end_date')->after('start_date'),
                    Toggle::make('is_active')->default(true)->inline(false),
                ]),
            Section::make('Expense')->columns(3)->schema([
                Select::make('expense_category_id')->label('Category')->required()->searchable()->options(fn () => ExpenseCategory::options()),
                TextInput::make('description')->maxLength(500)->columnSpan(2),
                TextInput::make('paid_to')->maxLength(255),
                ExpenseResource::supplierSelect(),
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable(),
                TextInput::make('amount')->label('Amount (before tax)')->required()->numeric()->minValue(0.001)->step('0.001'),
                Select::make('tax_rate_id')->label('VAT')->placeholder(__('No VAT'))
                    ->options(fn () => TaxRate::where('is_active', true)->get()->mapWithKeys(fn ($t) => [$t->id => $t->label()])),
                Select::make('payment_method')->required()->live()->default('bank')
                    ->options(collect(ExpensePaymentMethod::cases())->reject(fn ($m) => $m === ExpensePaymentMethod::Partial)->mapWithKeys(fn ($m) => [$m->value => $m->label()])),
                Select::make('paid_from_account_id')->label('Paid from')->options(fn () => ExpenseResource::cashBankOptions())
                    ->visible($paysNow)->required($paysNow),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('category'))
            ->defaultSort('next_run_date')
            ->columns([
                TextColumn::make('name')->searchable()->weight('bold')->description(fn (RecurringExpense $record) => $record->category?->name),
                TextColumn::make('frequency')->formatStateUsing(fn (Frequency $state) => $state->label())->badge()->color('gray'),
                TextColumn::make('amount')->formatStateUsing(fn ($state, RecurringExpense $record) => "{$record->currency} {$state}")->alignEnd(),
                TextColumn::make('next_run_date')->label('Next draft')->date()->sortable()->placeholder(__('Finished')),
                TextColumn::make('last_generated_for')->label('Last generated')->date()->placeholder(__('Never')),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageRecurringExpenses::route('/')];
    }
}
