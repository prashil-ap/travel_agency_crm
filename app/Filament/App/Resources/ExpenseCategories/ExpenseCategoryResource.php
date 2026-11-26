<?php

namespace App\Filament\App\Resources\ExpenseCategories;

use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Tenancy\TenantContext;
use BackedEnum;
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
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class ExpenseCategoryResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = ExpenseCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolder;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 12;

    protected static ?string $navigationLabel = 'Expense categories';

    public static function requiredModule(): Module
    {
        return Module::Expenses;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('code')->required()->maxLength(40)->alphaDash()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(TenantContext::class)->id()))
                ->disabled(fn (?ExpenseCategory $record) => (bool) $record?->is_system),
            Toggle::make('is_group')->label('This is a group (holds categories, not expenses)')->live()
                ->disabled(fn (?ExpenseCategory $record) => (bool) $record?->exists)->columnSpanFull(),
            Select::make('parent_id')->label('Group')
                ->options(fn () => ExpenseCategory::where('is_group', true)->orderBy('sort_order')->pluck('name', 'id'))
                ->hidden(fn (Get $get) => (bool) $get('is_group')),
            Select::make('account_id')->label('Ledger account')->searchable()
                ->options(fn () => Account::whereIn('type', [AccountType::Expense->value, AccountType::Asset->value])->where('is_group', false)->where('is_active', true)
                    ->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => "{$a->code} · {$a->name}"]))
                ->required(fn (Get $get) => ! $get('is_group'))
                ->hidden(fn (Get $get) => (bool) $get('is_group'))
                ->helperText(__('Approved expenses in this category are debited to this account.')),
            TextInput::make('sort_order')->integer()->default(0),
            Toggle::make('is_active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['parent', 'account']))
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')->searchable()->weight(fn (ExpenseCategory $record) => $record->is_group ? 'bold' : null)
                    ->description(fn (ExpenseCategory $record) => $record->parent?->name),
                TextColumn::make('code')->badge()->color('gray'),
                TextColumn::make('account')->label('Ledger account')->state(fn (ExpenseCategory $record) => $record->account ? "{$record->account->code} · {$record->account->name}" : null)
                    ->placeholder(fn (ExpenseCategory $record) => $record->is_group ? 'Group' : 'Not mapped'),
                IconColumn::make('is_system')->label('Default')->boolean(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->filters([TernaryFilter::make('is_group')->label('Groups')])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageExpenseCategories::route('/')];
    }
}
