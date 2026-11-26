<?php

namespace App\Filament\App\Resources\SupplierPayments;

use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Payables\Models\SupplierPayment;
use App\Domain\Payables\Services\PayablesService;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\Expenses\ExpenseResource;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SupplierPaymentResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = SupplierPayment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpRight;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 11;

    protected static ?string $navigationLabel = 'Supplier payments';

    protected static ?string $recordTitleAttribute = 'number';

    public static function requiredModule(): Module
    {
        return Module::Suppliers;
    }

    public static function form(Schema $schema): Schema
    {
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;

        return $schema->components([
            Section::make('Payment')->columns(3)->schema([
                ExpenseResource::supplierSelect()->required()->live()->placeholder(null)->helperText(null)->default(fn () => request()->integer('supplier') ?: null),
                DatePicker::make('payment_date')->required()->default(now())->maxDate(now()),
                Select::make('account_id')->label('Paid from')->required()->options(fn () => ExpenseResource::cashBankOptions()),
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable()->live(),
                TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001'),
                TextInput::make('reference')->maxLength(60)->placeholder(__('Cheque / transfer ref.')),
                Textarea::make('notes')->rows(1)->columnSpanFull(),
            ]),
            Section::make('Settle bills')
                ->description(__('Split one payment across several bills, or pay part of a bill. Anything not applied is kept as an advance to the supplier.'))
                ->schema([
                    Repeater::make('allocations')->hiddenLabel()->columns(2)
                        ->default(fn () => request()->integer('bill') ? [['bill_id' => request()->integer('bill'), 'amount' => null]] : [])
                        ->schema([
                            Select::make('bill_id')->label('Bill')->required()
                                ->options(fn (Get $get) => app(PayablesService::class)->openBills($get('../../supplier_id'), $get('../../currency'))),
                            TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001'),
                        ]),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpan(2)->columns(3)->schema([
                TextEntry::make('number')->weight('bold'),
                TextEntry::make('status')->badge()->color(fn ($state) => $state === 'void' ? 'danger' : 'success'),
                TextEntry::make('supplier.name')->label('Supplier'),
                TextEntry::make('payment_date')->date(),
                TextEntry::make('account.name')->label('Paid from'),
                TextEntry::make('reference')->placeholder('-'),
                TextEntry::make('journalEntry.number')->label('Journal entry')->placeholder(__('Not posted')),
                TextEntry::make('creator.name')->label('Recorded by')->placeholder('-'),
                TextEntry::make('void_reason')->color('danger')->visible(fn (SupplierPayment $record) => $record->isVoid()),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Amount')->columnSpan(1)->schema([
                TextEntry::make('amount')->formatStateUsing(fn ($state, SupplierPayment $record) => "{$record->currency} {$state}")->weight('bold'),
                TextEntry::make('unallocated_amount')->label('Advance (not applied)')->state(fn (SupplierPayment $record) => "{$record->currency} {$record->unallocated()}"),
            ]),
            Section::make('Applied to')->columnSpanFull()->schema([
                RepeatableEntry::make('allocations')->hiddenLabel()->columns(3)->placeholder(__('Not applied to any bill.'))->schema([
                    TextEntry::make('bill.number')->label('Bill'),
                    TextEntry::make('allocated_on')->date(),
                    TextEntry::make('amount'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['supplier', 'account']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->weight('bold'),
                TextColumn::make('supplier.name')->searchable()->limit(30),
                TextColumn::make('payment_date')->date()->sortable(),
                TextColumn::make('account.name')->label('Paid from'),
                TextColumn::make('reference')->searchable()->placeholder('-')->toggleable(),
                TextColumn::make('amount')->formatStateUsing(fn ($state, SupplierPayment $record) => "{$record->currency} {$state}")->alignEnd(),
                TextColumn::make('status')->badge()->color(fn ($state) => $state === 'void' ? 'danger' : 'success'),
            ])
            ->filters([SelectFilter::make('status')->options(['posted' => 'Posted', 'void' => 'Void'])])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSupplierPayments::route('/'),
            'create' => Pages\CreateSupplierPayment::route('/create'),
            'view' => Pages\ViewSupplierPayment::route('/{record}'),
        ];
    }
}
