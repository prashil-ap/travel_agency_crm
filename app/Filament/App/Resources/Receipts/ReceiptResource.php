<?php

namespace App\Filament\App\Resources\Receipts;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Enums\ReceiptMethod;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Tenancy\TenantContext;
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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ReceiptResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Receipt::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Sales & billing';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'number';

    public static function requiredModule(): Module
    {
        return Module::Invoicing;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /** Open invoices/debit notes of the customer in the currency, as "id => label". */
    public static function openDocuments(?int $customerId, ?string $currency): array
    {
        if (! $customerId || ! $currency) {
            return [];
        }

        return SalesDocument::where('customer_id', $customerId)->where('currency', $currency)
            ->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid])
            ->withAllocationTotals()->orderBy('due_date')->get()
            ->mapWithKeys(fn ($d) => [$d->id => "{$d->number} · due {$d->due_date?->format('d M')} · outstanding {$d->outstanding()}"])->all();
    }

    public static function form(Schema $schema): Schema
    {
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;

        return $schema->components([
            Section::make('Receipt')->columns(3)->schema([
                Select::make('customer_id')->label('Customer')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => Customer::where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->limit(20)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->name} ({$c->code})"]))
                    ->getOptionLabelUsing(fn ($value) => ($c = Customer::withTrashed()->find($value)) ? "{$c->name} ({$c->code})" : null),
                DatePicker::make('receipt_date')->required()->default(now())->maxDate(now()),
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable()->live(),
                TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001'),
                Select::make('method')->options(collect(ReceiptMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()]))->required(),
                TextInput::make('reference')->maxLength(60)->helperText(__('Cheque no. / transfer ref. (required for those methods)')),
                Textarea::make('notes')->rows(2)->columnSpanFull(),
            ]),
            Section::make('Apply to invoices')
                ->description(__('Optional. Split one payment across several invoices, or apply part of it. Anything not applied is held on account.'))
                ->schema([
                    Repeater::make('allocations')->hiddenLabel()->defaultItems(0)->columns(2)->schema([
                        Select::make('document_id')->label('Invoice / debit note')->required()
                            ->options(fn (Get $get) => static::openDocuments($get('../../customer_id'), $get('../../currency'))),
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
                TextEntry::make('customer.name')->label('Customer'),
                TextEntry::make('receipt_date')->date(),
                TextEntry::make('method')->formatStateUsing(fn (ReceiptMethod $state) => $state->label()),
                TextEntry::make('reference')->placeholder('-'),
                TextEntry::make('creator.name')->label('Recorded by')->placeholder('-'),
                TextEntry::make('void_reason')->color('danger')->visible(fn (Receipt $record) => $record->isVoid()),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Amount')->columnSpan(1)->schema([
                TextEntry::make('amount')->formatStateUsing(fn ($state, Receipt $record) => "{$record->currency} {$state}")->weight('bold'),
                TextEntry::make('unallocated')->label('On account (unapplied)')->state(fn (Receipt $record) => "{$record->currency} {$record->unallocated()}"),
                TextEntry::make('amount_base')->label('Amount (base)')->visible(fn (Receipt $record) => $record->currency !== app(TenantContext::class)->get()?->base_currency),
            ]),
            Section::make('Applied to')->columnSpanFull()->schema([
                RepeatableEntry::make('allocations')->hiddenLabel()->columns(3)->placeholder(__('Not applied to any invoice yet.'))->schema([
                    TextEntry::make('document.number')->label('Document'),
                    TextEntry::make('allocated_on')->date(),
                    TextEntry::make('amount'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->weight('bold'),
                TextColumn::make('customer.name')->searchable()->limit(30),
                TextColumn::make('receipt_date')->date()->sortable(),
                TextColumn::make('method')->formatStateUsing(fn (ReceiptMethod $state) => $state->label()),
                TextColumn::make('reference')->searchable()->placeholder('-')->toggleable(),
                TextColumn::make('amount')->formatStateUsing(fn ($state, Receipt $record) => "{$record->currency} {$state}"),
                TextColumn::make('status')->badge()->color(fn ($state) => $state === 'void' ? 'danger' : 'success'),
            ])
            ->filters([
                SelectFilter::make('method')->options(collect(ReceiptMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()])),
                SelectFilter::make('status')->options(['issued' => 'Issued', 'void' => 'Void']),
                Filter::make('receipt_date')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('receipt_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('receipt_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReceipts::route('/'),
            'create' => Pages\CreateReceipt::route('/create'),
            'view' => Pages\ViewReceipt::route('/{record}'),
        ];
    }
}
