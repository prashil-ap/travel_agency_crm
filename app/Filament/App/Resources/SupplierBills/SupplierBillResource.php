<?php

namespace App\Filament\App\Resources\SupplierBills;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Exceptions\PayablesRuleViolation;
use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use App\Filament\App\Support\DocumentsRelationManager;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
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

class SupplierBillResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = SupplierBill::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = 'Supplier bills';

    protected static ?string $recordTitleAttribute = 'number';

    public static function requiredModule(): Module
    {
        return Module::Suppliers;
    }

    public static function attempt(callable $callback, string $failTitle = 'Not saved'): mixed
    {
        try {
            return $callback();
        } catch (PayablesRuleViolation|PostingRejected|MissingExchangeRate|AuthorizationException $e) {
            Notification::make()->danger()->title($failTitle)->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    /** Accounts a bill line can be charged to: cost of sales, expenses and non-cash assets. */
    public static function lineAccountOptions(): array
    {
        return Account::whereIn('type', ['expense', 'asset'])->where('is_group', false)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('subtype')->orWhereNotIn('subtype', ['cash', 'bank', 'receivable']))
            ->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => "{$a->code} · {$a->name}"])->all();
    }

    public static function form(Schema $schema): Schema
    {
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;
        $supplier = ExpenseResource::supplierSelect()->required()->placeholder(null)->helperText(null);

        return $schema->components([
            Section::make('Bill')->columns(3)->schema([
                $supplier,
                TextInput::make('supplier_reference')->label('Supplier invoice no.')->maxLength(60),
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable(),
                DatePicker::make('bill_date')->required()->default(now())->maxDate(now()),
                DatePicker::make('due_date')->afterOrEqual('bill_date')->helperText(__('Leave empty to use the supplier\'s payment terms.')),
                Textarea::make('notes')->rows(1),
            ]),
            Section::make('Lines')->schema([
                Repeater::make('lines')->hiddenLabel()->minItems(1)->defaultItems(1)->columns(12)->schema([
                    Select::make('account_id')->label('Charge to')->required()->searchable()->options(fn () => static::lineAccountOptions())->columnSpan(4),
                    TextInput::make('description')->maxLength(500)->columnSpan(4),
                    TextInput::make('amount')->label('Net')->required()->numeric()->minValue(0.001)->step('0.001')->columnSpan(2),
                    Select::make('tax_rate_id')->label('VAT')->placeholder(__('None'))
                        ->options(fn () => TaxRate::where('is_active', true)->get()->mapWithKeys(fn ($t) => [$t->id => $t->label()]))->columnSpan(2),
                ]),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn ($state, SupplierBill $record) => "{$record->currency} {$state}";

        return $schema->columns(3)->components([
            Section::make()->columnSpan(2)->columns(3)->schema([
                TextEntry::make('number')->state(fn (SupplierBill $record) => $record->displayNumber())->weight('bold'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (BillStatus $state) => $state->label())->color(fn (BillStatus $state) => $state->tone()),
                TextEntry::make('supplier.name')->label('Supplier'),
                TextEntry::make('supplier_reference')->label('Supplier invoice no.')->placeholder('-'),
                TextEntry::make('bill_date')->date(),
                TextEntry::make('due_date')->date()->color(fn (SupplierBill $record) => $record->status->isOpen() && $record->due_date->isPast() ? 'danger' : null),
                TextEntry::make('journalEntry.number')->label('Journal entry')->placeholder(__('Not posted')),
                TextEntry::make('creator.name')->label('Recorded by')->placeholder('-'),
                TextEntry::make('void_reason')->color('danger')->visible(fn (SupplierBill $record) => $record->status === BillStatus::Void),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Amount')->columnSpan(1)->schema([
                TextEntry::make('subtotal')->label('Net')->formatStateUsing($money),
                TextEntry::make('tax_total')->label('VAT')->formatStateUsing($money),
                TextEntry::make('total')->formatStateUsing($money)->weight('bold'),
                TextEntry::make('paid_amount')->label('Paid')->state(fn (SupplierBill $record) => "{$record->currency} {$record->paid()}"),
                TextEntry::make('outstanding_amount')->label('Outstanding')->state(fn (SupplierBill $record) => "{$record->currency} {$record->outstanding()}")->color('danger'),
            ]),
            Section::make('Lines')->columnSpanFull()->schema([
                RepeatableEntry::make('lines')->hiddenLabel()->columns(5)->schema([
                    TextEntry::make('account.name')->label('Account'),
                    TextEntry::make('description')->columnSpan(2),
                    TextEntry::make('amount')->label('Net'),
                    TextEntry::make('line_total')->label('Total'),
                ]),
            ]),
            Section::make('Payments')->columnSpanFull()->visible(fn (SupplierBill $record) => $record->allocations->isNotEmpty())->schema([
                RepeatableEntry::make('allocations')->hiddenLabel()->columns(3)->schema([
                    TextEntry::make('payment.number')->label('Payment'),
                    TextEntry::make('allocated_on')->date(),
                    TextEntry::make('amount'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['supplier', 'allocations']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->state(fn (SupplierBill $record) => $record->displayNumber())->searchable()->weight('bold'),
                TextColumn::make('supplier.name')->searchable()->limit(30),
                TextColumn::make('supplier_reference')->label('Their ref.')->searchable()->placeholder('-'),
                TextColumn::make('bill_date')->date()->sortable(),
                TextColumn::make('due_date')->date()->sortable()
                    ->color(fn (SupplierBill $record) => $record->status->isOpen() && $record->due_date->isPast() ? 'danger' : null),
                TextColumn::make('total')->formatStateUsing(fn ($state, SupplierBill $record) => "{$record->currency} {$state}")->alignEnd(),
                TextColumn::make('outstanding')->state(fn (SupplierBill $record) => $record->outstanding())->alignEnd(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (BillStatus $state) => $state->label())->color(fn (BillStatus $state) => $state->tone()),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(BillStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                Filter::make('overdue')->query(fn (Builder $query) => $query->whereIn('status', ['posted', 'partially_paid'])->whereDate('due_date', '<', now())),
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
            'index' => Pages\ListSupplierBills::route('/'),
            'create' => Pages\CreateSupplierBill::route('/create'),
            'view' => Pages\ViewSupplierBill::route('/{record}'),
            'edit' => Pages\EditSupplierBill::route('/{record}/edit'),
        ];
    }
}
