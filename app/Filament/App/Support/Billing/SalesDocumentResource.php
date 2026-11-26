<?php

namespace App\Filament\App\Support\Billing;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Billing\Services\BillableItems;
use App\Domain\MasterData\Models\Currency;
use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Support\DocumentsRelationManager;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Shared screen definition for quotations, invoices, credit notes and debit notes. */
abstract class SalesDocumentResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = SalesDocument::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Sales & billing';

    protected static ?string $recordTitleAttribute = 'number';

    abstract public static function documentType(): DocumentType;

    public static function requiredModule(): Module
    {
        return Module::Invoicing;
    }

    /** English singular label; TranslatesResourceLabels translates it (and its English plural). */
    protected static function baseModelLabel(): string
    {
        return strtolower(static::documentType()->englishLabel());
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('type', static::documentType()->value)->with('customer');
    }

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can('invoices.view');
    }

    public static function canCreate(): bool
    {
        return (bool) auth()->user()?->can(static::documentType() === DocumentType::CreditNote ? 'invoices.credit_notes' : 'invoices.create');
    }

    public static function canEdit(Model $record): bool
    {
        return $record->isDraft() && static::canCreate();
    }

    public static function canDelete(Model $record): bool
    {
        return false; // drafts are deleted via the view page action (service + audit)
    }

    public static function lineRepeater(): Repeater
    {
        return Repeater::make('lines')->required()->minItems(1)->reorderable()->cloneable()
            ->columns(12)->defaultItems(1)
            ->schema([
                Hidden::make('source'),
                // Row 1: what it is. Row 2: the numbers. (Six fields in one row left Quantity and
                // Discount ~60px wide.) Stacks to one column on small screens.
                TextInput::make('description')->required()->maxLength(500)->columnSpan(['default' => 12, 'md' => 6]),
                Select::make('service_category_id')->label('Category')->columnSpan(['default' => 12, 'md' => 3])
                    ->options(fn () => ServiceCategory::available()->pluck('name', 'id')),
                TextInput::make('quantity')->numeric()->minValue(0.001)->default(1)->required()->columnSpan(['default' => 12, 'md' => 3]),
                TextInput::make('unit_price')->label('Unit price')->numeric()->minValue(0)->step('0.001')->required()->columnSpan(['default' => 12, 'md' => 4]),
                TextInput::make('discount_amount')->label('Discount')->numeric()->minValue(0)->step('0.001')->default('0')->columnSpan(['default' => 12, 'md' => 4])
                    ->visible(fn () => auth()->user()?->can('invoices.discount')),
                Select::make('tax_rate_id')->label('Tax')->columnSpan(['default' => 12, 'md' => 4])
                    ->options(fn () => TaxRate::where('is_active', true)->get()->mapWithKeys(fn ($t) => [$t->id => $t->label()]))
                    ->default(fn () => TaxRate::where('is_default', true)->where('is_active', true)->value('id')),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        $type = static::documentType();
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;

        return $schema->components([
            Section::make($type->label())->columns(4)->schema(array_values(array_filter([
                Select::make('customer_id')->label('Customer')->required()->searchable()->live()->columnSpan(2)
                    ->getSearchResultsUsing(fn (string $search) => Customer::where('status', 'active')
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->limit(20)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->name} ({$c->code})"]))
                    ->getOptionLabelUsing(fn ($value) => ($c = Customer::withTrashed()->find($value)) ? "{$c->name} ({$c->code})" : null),
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable()->live(),
                DatePicker::make('issue_date')->required()->default(now()),
                $type->isReceivable() ? DatePicker::make('due_date')->helperText(__('Blank = customer payment terms')) : null,
                $type === DocumentType::Quotation ? DatePicker::make('valid_until')->helperText(__('Blank = default validity')) : null,
                in_array($type, [DocumentType::CreditNote, DocumentType::DebitNote], true)
                    ? Select::make('related_document_id')->label('Against invoice')->required($type === DocumentType::CreditNote)->searchable()
                        ->options(fn (Get $get) => $get('customer_id') ? SalesDocument::where('customer_id', $get('customer_id'))
                            ->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
                            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid, DocumentStatus::Paid])
                            ->latest('issue_date')->limit(100)->get()->mapWithKeys(fn ($d) => [$d->id => "{$d->number} · {$d->currency} {$d->total}"]) : [])
                    : null,
                TextInput::make('customer_reference')->label('Customer ref. / PO')->maxLength(60),
            ]))),
            Section::make('Add booking items')->collapsible()
                ->visible(fn () => $type !== DocumentType::CreditNote)
                ->description(__('Unbilled tickets, services and charges of this customer in the selected currency. They are added as lines (choose tax per line).'))
                ->schema([
                    Select::make('booking_items')->hiddenLabel()->multiple()->searchable()->dehydrated()
                        ->options(fn (Get $get) => $get('customer_id') && $get('currency')
                            ? collect(app(BillableItems::class)->forCustomer((int) $get('customer_id'), $get('currency')))->map(fn ($i) => $i['label'])->all() : []),
                ]),
            Section::make('Lines')->schema([static::lineRepeater()]),
            Section::make($type === DocumentType::CreditNote ? 'Notes' : 'Notes & terms')->columns(2)->schema([
                Textarea::make('notes')->rows(3),
                Textarea::make('terms')->rows(3)->visible($type !== DocumentType::CreditNote),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn (string $field) => TextEntry::make($field)->formatStateUsing(fn ($state, SalesDocument $record) => "{$record->currency} {$state}");

        return $schema->columns(3)->components([
            Section::make()->columnSpan(2)->columns(3)->schema([
                TextEntry::make('number')->state(fn (SalesDocument $record) => $record->displayNumber())->weight('bold'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (DocumentStatus $state) => $state->label())->color(fn (DocumentStatus $state) => $state->color()),
                TextEntry::make('customer.name')->label('Customer'),
                TextEntry::make('issue_date')->date(),
                TextEntry::make('due_date')->date()->placeholder('-')->visible(fn (SalesDocument $record) => $record->type->isReceivable()),
                TextEntry::make('valid_until')->date()->placeholder('-')->visible(fn (SalesDocument $record) => $record->type === DocumentType::Quotation),
                TextEntry::make('related.number')->label('Related document')->placeholder('-'),
                TextEntry::make('customer_reference')->label('Customer ref.')->placeholder('-'),
                TextEntry::make('issuer.name')->label('Issued by')->placeholder('-'),
                TextEntry::make('void_reason')->label('Void reason')->color('danger')->visible(fn (SalesDocument $record) => $record->status === DocumentStatus::Void),
            ]),
            Section::make('Totals')->columnSpan(1)->schema([
                $money('subtotal'),
                $money('discount_total')->label('Discount')->visible(fn (SalesDocument $record) => (float) $record->discount_total > 0),
                $money('tax_total')->label('Tax'),
                $money('total')->weight('bold'),
                TextEntry::make('balance')->label(fn (SalesDocument $record) => $record->type === DocumentType::CreditNote ? 'Unapplied credit' : 'Balance due')
                    ->weight('bold')->color('warning')
                    ->state(fn (SalesDocument $record) => $record->currency.' '.($record->type === DocumentType::CreditNote ? $record->unapplied() : $record->outstanding()))
                    ->visible(fn (SalesDocument $record) => $record->status->isFinal() && $record->type !== DocumentType::Quotation),
                TextEntry::make('total_base')->label('Total (base)')
                    ->visible(fn (SalesDocument $record) => $record->status->isFinal() && $record->currency !== app(TenantContext::class)->get()?->base_currency),
            ]),
            Section::make('Lines')->columnSpanFull()->schema([
                RepeatableEntry::make('lines')->hiddenLabel()->columns(6)->schema([
                    TextEntry::make('description')->columnSpan(2),
                    TextEntry::make('quantity')->formatStateUsing(fn ($state) => rtrim(rtrim($state, '0'), '.')),
                    TextEntry::make('unit_price'),
                    TextEntry::make('tax_amount')->label('Tax')->formatStateUsing(fn ($state, $record) => (float) $record->tax_rate ? "{$state} (".rtrim(rtrim($record->tax_rate, '0'), '.').'%)' : '-'),
                    TextEntry::make('line_total')->label('Amount')->weight('bold'),
                ]),
            ]),
            Section::make('Notes')->columnSpanFull()->collapsed()->schema([
                TextEntry::make('notes')->placeholder('-'),
                TextEntry::make('terms')->placeholder('-'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (\Illuminate\Database\Eloquent\Builder $query) => $query->with('customer'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->weight('bold')->placeholder(__('Draft')),
                TextColumn::make('customer.name')->searchable()->limit(30),
                TextColumn::make('issue_date')->date()->sortable(),
                TextColumn::make('due_date')->date()->sortable()->toggleable()
                    ->color(fn (SalesDocument $record) => $record->due_date?->isPast() && in_array($record->status, [DocumentStatus::Issued, DocumentStatus::PartiallyPaid], true) ? 'danger' : null)
                    ->visible(static::documentType()->isReceivable()),
                TextColumn::make('total')->formatStateUsing(fn ($state, SalesDocument $record) => "{$record->currency} {$state}")->sortable(),
                TextColumn::make('status')->badge()->formatStateUsing(fn (DocumentStatus $state) => $state->label())->color(fn (DocumentStatus $state) => $state->color()),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(DocumentStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                SelectFilter::make('customer_id')->label('Customer')->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Customer::where('name', 'like', "%{$search}%")->limit(20)->pluck('name', 'id')->all()),
                Filter::make('overdue')->label('Overdue')->visible(static::documentType()->isReceivable())
                    ->query(fn (Builder $query) => $query->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid])->whereDate('due_date', '<', now())),
                Filter::make('issue_date')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('issue_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('issue_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }
}
