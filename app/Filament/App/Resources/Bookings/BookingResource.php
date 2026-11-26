<?php

namespace App\Filament\App\Resources\Bookings;

use App\Domain\Flights\Enums\BookingStatus;
use App\Domain\Flights\Enums\BookingType;
use App\Domain\Flights\Enums\TripType;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Filament\App\Resources\Bookings\Pages\CreateBooking;
use App\Filament\App\Resources\Bookings\Pages\EditBooking;
use App\Filament\App\Resources\Bookings\Pages\ListBookings;
use App\Filament\App\Resources\Bookings\Pages\ViewBooking;
use App\Filament\App\Resources\Bookings\RelationManagers\HistoryRelationManager;
use App\Filament\App\Resources\Bookings\RelationManagers\PassengersRelationManager;
use App\Filament\App\Resources\Bookings\RelationManagers\TicketsRelationManager;
use App\Filament\App\Support\DocumentsRelationManager;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class BookingResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Booking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = 'Travel operations';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function requiredModule(): Module
    {
        return Module::Flights;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['reference', 'pnr', 'customer.name', 'tickets.ticket_number', 'passengers.last_name'];
    }

    private static function options(string $enum): array
    {
        return collect($enum::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Booking')->columns(3)->schema([
                Select::make('customer_id')->label('Customer')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Customer::query()
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"))
                        ->where('status', 'active')->limit(20)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->name} ({$c->code})"]))
                    ->getOptionLabelUsing(fn ($value) => ($c = Customer::withTrashed()->find($value)) ? "{$c->name} ({$c->code})" : null)
                    ->disabled(fn (?Booking $record) => $record?->tickets()->exists()),
                TextInput::make('pnr')->label('PNR')->maxLength(8)->regex('/^[A-Za-z0-9]{5,8}$/')
                    ->helperText(__('Airline / GDS record locator')),
                DatePicker::make('booking_date')->required()->default(now()),
                Select::make('type')->options(self::options(BookingType::class))->default(BookingType::Flight->value)->required()
                    ->disabledOn('edit'),
                Select::make('trip_type')->options(self::options(TripType::class))->default(TripType::Return->value)->required(),
                Select::make('supplier_id')->label('Supplier')->searchable()
                    ->options(fn () => Supplier::where('status', 'active')->orderBy('name')->pluck('name', 'id'))
                    ->visible(fn () => app(ModuleAccess::class)->enabled(Module::Suppliers)),
                Textarea::make('notes')->columnSpanFull()->rows(2),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Booking')->columnSpan(2)->columns(3)->schema([
                TextEntry::make('reference')->weight('bold'),
                TextEntry::make('pnr')->label('PNR')->placeholder('-')->copyable(),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (BookingStatus $state) => $state->label())->color(fn (BookingStatus $state) => $state->color()),
                TextEntry::make('customer.name')->label('Customer'),
                TextEntry::make('supplier.name')->label('Supplier')->placeholder('-'),
                TextEntry::make('booking_date')->date(),
                TextEntry::make('type')->formatStateUsing(fn (BookingType $state) => $state->label()),
                TextEntry::make('trip_type')->formatStateUsing(fn (TripType $state) => $state->label()),
                TextEntry::make('booker.name')->label('Booked by')->placeholder('-'),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Profitability')->columnSpan(1)
                ->description(__('Base currency, from tickets and their charges/refunds. Final figures come from accounting.'))
                ->schema([
                    TextEntry::make('p_revenue')->label('Revenue')->state(fn (Booking $record) => self::money($record, 'revenue')),
                    TextEntry::make('p_cost')->label('Cost')->state(fn (Booking $record) => self::money($record, 'cost')),
                    TextEntry::make('p_profit')->label('Profit')->weight('bold')->state(fn (Booking $record) => self::money($record, 'profit'))
                        ->color(fn (Booking $record) => str_starts_with(self::figures($record)['profit'], '-') ? 'danger' : 'success'),
                    TextEntry::make('p_margin')->label('Margin')->state(fn (Booking $record) => self::figures($record)['margin'] !== null ? self::figures($record)['margin'].'%' : '-'),
                    TextEntry::make('p_invoiced')->label('Invoiced (net)')->state(fn (Booking $record) => self::money($record, 'invoiced')),
                    TextEntry::make('p_not_invoiced')->label('Not yet invoiced')->state(fn (Booking $record) => self::money($record, 'not_invoiced'))
                        ->color(fn (Booking $record) => (float) self::figures($record)['not_invoiced'] > 0 ? 'warning' : null),
                    TextEntry::make('p_posted')->label('Tickets posted to accounts')
                        ->state(fn (Booking $record) => self::figures($record)['posted'].' of '.self::figures($record)['tickets']),
                ]),
        ]);
    }

    /** Profitability figures, computed once per booking instance. */
    private static function figures(Booking $booking): array
    {
        static $cache = null;
        $cache ??= new \WeakMap;

        return $cache[$booking] ??= app(\App\Domain\Flights\Services\BookingProfitability::class)->forBooking($booking);
    }

    private static function money(Booking $booking, string $key): string
    {
        return app(\App\Domain\Tenancy\TenantContext::class)->getOrFail()->base_currency.' '.self::figures($booking)[$key];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'booker'])->withCount(['passengers', 'tickets']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->sortable()->weight('bold'),
                TextColumn::make('pnr')->label('PNR')->searchable()->placeholder('-'),
                TextColumn::make('customer.name')->searchable()->limit(30),
                TextColumn::make('booking_date')->date()->sortable(),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (BookingStatus $state) => $state->label())->color(fn (BookingStatus $state) => $state->color()),
                TextColumn::make('passengers_count')->label('Pax'),
                TextColumn::make('tickets_count')->label('Tickets'),
                TextColumn::make('booker.name')->label('Booked by')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::options(BookingStatus::class)),
                SelectFilter::make('type')->options(self::options(BookingType::class)),
                Filter::make('booking_date')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('booking_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('booking_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [
            PassengersRelationManager::class,
            TicketsRelationManager::class,
            HistoryRelationManager::class,
            DocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBookings::route('/'),
            'create' => CreateBooking::route('/create'),
            'view' => ViewBooking::route('/{record}'),
            'edit' => EditBooking::route('/{record}/edit'),
        ];
    }
}
