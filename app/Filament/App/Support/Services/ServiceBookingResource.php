<?php

namespace App\Filament\App\Support\Services;

use App\Domain\Flights\Models\Booking;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Tenancy\TenantContext;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\ServiceTypes;
use App\Domain\TravelServices\Services\ServiceBookingService;
use App\Filament\App\Support\DocumentsRelationManager;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared screen definition for every optional travel service module. Each module resource
 * declares its module, labels and module-specific form/infolist/table fields.
 */
abstract class ServiceBookingResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = ServiceBooking::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Travel operations';

    protected static ?string $recordTitleAttribute = 'reference';

    abstract public static function module(): Module;

    /** Module-specific form fields (state is nested under "detail"). */
    abstract public static function detailFields(): array;

    /** Module-specific view entries (state path "detail.*"). */
    abstract public static function detailEntries(): array;

    /** Extra list columns. */
    public static function detailColumns(): array
    {
        return [];
    }

    public static function dateLabels(): array
    {
        return ['Service date', 'End date'];
    }

    public static function requiredModule(): Module
    {
        return static::module();
    }

    /** English singular label; TranslatesResourceLabels translates it (and its English plural). */
    protected static function baseModelLabel(): string
    {
        return strtolower(ServiceTypes::get(static::module())->label);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->forModule(static::module())
            ->with(['customer', ServiceTypes::get(static::module())->relation]);
    }

    public static function permission(string $action): string
    {
        return ServiceTypes::get(static::module())->permission($action);
    }

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can(static::permission('view'));
    }

    public static function canCreate(): bool
    {
        return (bool) auth()->user()?->can(static::permission('create'));
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return (bool) auth()->user()?->can(static::permission('update')) && $record->status->isOpen();
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false; // handled by the view page action through the service
    }

    public static function form(Schema $schema): Schema
    {
        [$startLabel, $endLabel] = static::dateLabels();
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;

        return $schema->components([
            Section::make('Booking')->columns(3)->schema([
                Select::make('customer_id')->label('Customer')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Customer::where('status', 'active')
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->limit(20)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->name} ({$c->code})"]))
                    ->getOptionLabelUsing(fn ($value) => ($c = Customer::withTrashed()->find($value)) ? "{$c->name} ({$c->code})" : null)
                    ->live()->disabledOn('edit'),
                Select::make('supplier_id')->label('Supplier')->searchable()
                    ->options(fn () => Supplier::where('status', 'active')->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn () => app(ModuleAccess::class)->enabled(Module::Suppliers)),
                TextInput::make('supplier_reference')->label('Supplier / confirmation ref.')->maxLength(60),
                DatePicker::make('service_date')->label($startLabel)->required(),
                DatePicker::make('end_date')->label($endLabel),
                Select::make('booking_id')->label('Linked flight booking')->searchable()
                    ->options(fn ($get) => $get('customer_id')
                        ? Booking::where('customer_id', $get('customer_id'))->latest()->limit(50)->get()
                            ->mapWithKeys(fn ($b) => [$b->id => trim("{$b->reference} {$b->pnr}")]) : [])
                    ->visible(fn () => app(ModuleAccess::class)->enabled(Module::Flights)),
            ]),
            Section::make(ServiceTypes::get(static::module())->label.' details')
                ->schema([Group::make(static::detailFields())->statePath('detail')->columns(3)]),
            Section::make('Price')->columns(3)->schema([
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable()
                    ->helperText(fn () => __('Converted to :currency with the exchange rate on the booking date.', ['currency' => $base()])),
                TextInput::make('purchase_cost')->label('Purchase cost (net to supplier)')->required()->numeric()->minValue(0)->step('0.001'),
                TextInput::make('selling_price')->label('Selling price (to customer)')->required()->numeric()->minValue(0)->step('0.001'),
            ]),
            Textarea::make('notes')->rows(2)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        [$startLabel, $endLabel] = static::dateLabels();

        return $schema->columns(3)->components([
            Section::make('Booking')->columnSpan(2)->columns(3)->schema([
                TextEntry::make('reference')->weight('bold'),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (ServiceStatus $state) => $state->label())->color(fn (ServiceStatus $state) => $state->color()),
                TextEntry::make('customer.name')->label('Customer'),
                TextEntry::make('supplier.name')->label('Supplier')->placeholder('-'),
                TextEntry::make('supplier_reference')->label('Supplier ref.')->placeholder('-')->copyable(),
                TextEntry::make('flightBooking.reference')->label('Flight booking')->placeholder('-'),
                TextEntry::make('service_date')->label($startLabel)->date(),
                TextEntry::make('end_date')->label($endLabel)->date()->placeholder('-'),
                TextEntry::make('creator.name')->label('Created by')->placeholder('-'),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Price & profitability')->columnSpan(1)->schema([
                TextEntry::make('selling_price')->label('Selling price')->formatStateUsing(fn ($state, ServiceBooking $record) => "{$record->currency} {$state}"),
                TextEntry::make('purchase_cost')->label('Purchase cost')->formatStateUsing(fn ($state, ServiceBooking $record) => "{$record->currency} {$state}"),
                TextEntry::make('p_profit')->label('Profit (base, incl. charges/refunds)')->weight('bold')
                    ->state(function (ServiceBooking $record) {
                        $p = app(ServiceBookingService::class)->profitability($record);

                        return "{$p['currency']} {$p['profit']}";
                    }),
            ]),
            Section::make(ServiceTypes::get(static::module())->label.' details')->columnSpanFull()->columns(3)
                ->schema(static::detailEntries()),
        ]);
    }

    public static function table(Table $table): Table
    {
        [$startLabel] = static::dateLabels();

        return $table
            ->defaultSort('service_date', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->sortable()->weight('bold'),
                TextColumn::make('customer.name')->searchable()->limit(30),
                ...static::detailColumns(),
                TextColumn::make('service_date')->label($startLabel)->date()->sortable(),
                TextColumn::make('selling_price')->label('Sell')->formatStateUsing(fn ($state, ServiceBooking $record) => "{$record->currency} {$state}"),
                TextColumn::make('profit_base')->label('Profit (base)')->toggleable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (ServiceStatus $state) => $state->label())->color(fn (ServiceStatus $state) => $state->color()),
            ])
            ->filters([
                SelectFilter::make('status')->options(collect(ServiceStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])),
                Filter::make('service_date')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('service_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('service_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [ServiceGuestsRelationManager::class, ServiceHistoryRelationManager::class, DocumentsRelationManager::class];
    }
}
