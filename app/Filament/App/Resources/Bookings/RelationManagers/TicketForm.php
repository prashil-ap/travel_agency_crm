<?php

namespace App\Filament\App\Resources\Bookings\RelationManagers;

use App\Domain\Flights\Enums\TravelClass;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketSegment;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Support\Fields\MasterDataSelect;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;

/** Form pieces shared by the issue / edit / reissue / date-change actions. */
final class TicketForm
{
    public static function details(Booking $booking, bool $includeAmounts = true): array
    {
        $base = app(TenantContext::class)->getOrFail()->base_currency;

        return [
            Section::make('Ticket')->columns(3)->schema([
                Select::make('passenger_id')->label('Passenger')->required()
                    ->options(fn () => $booking->passengers()->get()->mapWithKeys(fn ($p) => [$p->id => $p->ticketName()])),
                MasterDataSelect::airline('airline_id', 'Validating airline')->required(),
                TextInput::make('ticket_number')->required()->maxLength(20)->placeholder(__('910-1234567890')),
                DatePicker::make('issue_date')->required()->default(now())->maxDate(now()),
                Select::make('travel_class')->options(collect(TravelClass::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))
                    ->default('economy')->required(),
                TextInput::make('baggage_allowance')->maxLength(60)->placeholder(__('30 kg / 2PC')),
                TextInput::make('fare_basis')->maxLength(20),
            ]),
            ...($includeAmounts ? [Section::make('Fare')->columns(3)->schema([
                Select::make('currency')->options(fn () => Currency::options())->default($base)->required()->searchable()
                    ->helperText(__('Converted to :currency with the exchange rate on the issue date.', ['currency' => $base])),
                TextInput::make('purchase_cost')->label('Purchase cost (net to supplier)')->required()->numeric()->minValue(0)->step('0.001'),
                TextInput::make('selling_price')->label('Selling price (to customer)')->required()->numeric()->minValue(0)->step('0.001'),
            ])] : []),
            Textarea::make('notes')->rows(2),
        ];
    }

    public static function segments(): Repeater
    {
        return Repeater::make('segments')->label('Flight segments')->required()->minItems(1)->maxItems(12)
            ->reorderable()->collapsible()->cloneable()
            ->itemLabel(fn (array $state) => trim(($state['flight_number'] ?? '').' '.($state['departure_at'] ?? '')) ?: 'Segment')
            ->schema([
                Grid::make(4)->schema([
                    MasterDataSelect::airline('airline_id', 'Airline')->required(),
                    TextInput::make('flight_number')->required()->maxLength(8)->placeholder(__('WY101')),
                    MasterDataSelect::airport('departure_airport_id', 'From')->required(),
                    MasterDataSelect::airport('arrival_airport_id', 'To')->required(),
                    DateTimePicker::make('departure_at')->label('Departs (local)')->required()->seconds(false),
                    DateTimePicker::make('arrival_at')->label('Arrives (local)')->required()->seconds(false),
                    TextInput::make('booking_class')->label('RBD')->maxLength(2),
                ]),
            ]);
    }

    public static function charges(bool $refunds = false): array
    {
        return [
            Section::make($refunds ? 'Refund amounts' : 'Charges')
                ->description(__('In the ticket currency. Record supplier and customer amounts separately: they are accounted for differently.'))
                ->columns(2)->schema(array_values(array_filter([
                    $refunds ? TextInput::make('supplier_refund')->label('Refund from supplier')->numeric()->minValue(0)->step('0.001')->default('0') : null,
                    $refunds ? TextInput::make('customer_refund')->label('Refund to customer')->numeric()->minValue(0)->step('0.001')->default('0') : null,
                    TextInput::make('supplier_charge')->label('Supplier charge (penalty / fare difference we pay)')->numeric()->minValue(0)->step('0.001')->default('0'),
                    TextInput::make('customer_charge')->label('Customer charge (fee we collect)')->numeric()->minValue(0)->step('0.001')->default('0'),
                ]))),
            Textarea::make('reason')->required()->maxLength(255)->rows(2),
        ];
    }

    /** Current segments as repeater state. */
    public static function segmentState(Ticket $ticket): array
    {
        return $ticket->segments()->get()->map(fn (TicketSegment $s) => [
            'airline_id' => $s->airline_id,
            'flight_number' => $s->flight_number,
            'departure_airport_id' => $s->departure_airport_id,
            'arrival_airport_id' => $s->arrival_airport_id,
            'departure_at' => $s->departure_at->format('Y-m-d H:i'),
            'arrival_at' => $s->arrival_at->format('Y-m-d H:i'),
            'booking_class' => $s->booking_class,
        ])->all();
    }
}
