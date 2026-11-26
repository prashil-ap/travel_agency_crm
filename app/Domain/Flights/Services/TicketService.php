<?php

namespace App\Domain\Flights\Services;

use App\Domain\Flights\Enums\TicketEventType;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\BookingPassenger;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\Flights\Models\TicketSegment;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\MasterData\Services\MasterDataSearch;
use App\Domain\Shared\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Every ticket operation: issue, edit, void, cancel, refund, reissue, date change.
 * Each runs in a transaction, locks the ticket, converts amounts to base currency with the rate
 * in force on the operation date, writes an append-only TicketEvent and refreshes the booking.
 *
 * Amount inputs are decimal strings in the ticket's currency.
 *   supplier_charge  – we pay/owe the supplier (penalty, fare difference)
 *   customer_charge  – we charge the customer (penalty, fee)
 *   supplier_refund  – supplier refunds us
 *   customer_refund  – we refund the customer
 */
class TicketService
{
    public function __construct(
        private ExchangeRateService $fx,
        private BookingService $bookings,
        private MasterDataSearch $usage,
    ) {}

    /**
     * @param  array{passenger_id:int, airline_id:int, ticket_number:string, issue_date?:string, travel_class?:string, baggage_allowance?:?string, fare_basis?:?string, currency?:string, purchase_cost:string, selling_price:string, notes?:?string}  $data
     * @param  list<array>  $segments
     */
    public function issue(Booking $booking, array $data, array $segments): Ticket
    {
        $this->authorize('bookings.create');

        return DB::transaction(function () use ($booking, $data, $segments) {
            Booking::whereKey($booking->id)->lockForUpdate()->first();
            $this->assertPassengerOnBooking($booking, (int) $data['passenger_id']);
            $this->assertAirline((int) $data['airline_id']);
            $number = $this->normaliseTicketNumber($data['ticket_number']);
            $this->assertTicketNumberFree($number);
            $segments = $this->validatedSegments($segments);

            $ticket = new Ticket(Arr::only($data, ['passenger_id', 'airline_id', 'travel_class', 'baggage_allowance', 'fare_basis', 'notes']));
            $ticket->fill([
                'booking_id' => $booking->id,
                'ticket_number' => $number,
                'issue_date' => $data['issue_date'] ?? now()->toDateString(),
                'currency' => strtoupper($data['currency'] ?? $this->fx->baseCurrency()),
                'status' => TicketStatus::Issued,
                'issued_by' => auth()->id(),
            ]);
            $this->applyAmounts($ticket, $data['purchase_cost'], $data['selling_price']);
            $ticket->save();
            $this->replaceSegments($ticket, $segments);

            $this->event($ticket, TicketEventType::Issued, details: ['ticket_number' => $number] + $this->amountSnapshot($ticket));
            $this->bookings->refreshStatus($booking);

            return $ticket->load('segments');
        });
    }

    /** Edit before accounting posting. Segments are replaced when provided. */
    public function update(Ticket $ticket, array $data, ?array $segments = null): Ticket
    {
        $this->authorize('bookings.update');

        return DB::transaction(function () use ($ticket, $data, $segments) {
            $ticket = $this->lock($ticket);
            $this->assertIssued($ticket);
            if ($ticket->isPosted()) {
                throw new BookingRuleViolation('This ticket is posted to accounting. Use cancel, refund or reissue instead.');
            }

            $before = $ticket->only(['ticket_number', 'airline_id', 'passenger_id', 'travel_class', 'baggage_allowance', 'currency', 'purchase_cost', 'selling_price', 'issue_date']);

            if (isset($data['ticket_number'])) {
                $number = $this->normaliseTicketNumber($data['ticket_number']);
                if ($number !== $ticket->ticket_number) {
                    $this->assertTicketNumberFree($number);
                }
                $data['ticket_number'] = $number;
            }
            if (isset($data['passenger_id'])) {
                $this->assertPassengerOnBooking($ticket->booking, (int) $data['passenger_id']);
            }
            if (isset($data['airline_id'])) {
                $this->assertAirline((int) $data['airline_id']);
            }

            $ticket->fill(Arr::only($data, ['ticket_number', 'passenger_id', 'airline_id', 'issue_date', 'travel_class', 'baggage_allowance', 'fare_basis', 'notes']));
            if (isset($data['currency'])) {
                $ticket->currency = strtoupper($data['currency']);
            }
            $this->applyAmounts($ticket, $data['purchase_cost'] ?? $ticket->purchase_cost, $data['selling_price'] ?? $ticket->selling_price);
            $ticket->save();

            $oldSegments = null;
            if ($segments !== null) {
                $oldSegments = $this->segmentSnapshot($ticket);
                $this->replaceSegments($ticket, $this->validatedSegments($segments));
            }

            $after = $ticket->only(array_keys($before));
            $changed = array_keys(array_filter($after, fn ($v, $k) => (string) ($v instanceof \BackedEnum ? $v->value : $v) !== (string) (($before[$k] ?? null) instanceof \BackedEnum ? $before[$k]->value : ($before[$k] ?? null)), ARRAY_FILTER_USE_BOTH));
            $this->event($ticket, TicketEventType::Updated, details: array_filter([
                'changed' => $changed ?: null,
                'before' => $changed ? $this->plain(Arr::only($before, $changed)) : null,
                'after' => $changed ? $this->plain(Arr::only($after, $changed)) : null,
                'segments_before' => $oldSegments,
            ]));

            return $ticket->load('segments');
        });
    }

    /** Same-day void before posting: the ticket is treated as never sold. */
    public function void(Ticket $ticket, string $reason): Ticket
    {
        $this->authorize('bookings.cancel');

        return DB::transaction(function () use ($ticket, $reason) {
            $ticket = $this->lock($ticket);
            $this->assertIssued($ticket);
            if ($ticket->isPosted()) {
                throw new BookingRuleViolation('Posted tickets cannot be voided; cancel or refund them.');
            }
            $ticket->forceFill(['status' => TicketStatus::Void])->save();
            $this->event($ticket, TicketEventType::Voided, reason: $this->requireReason($reason));
            $this->bookings->refreshStatus($ticket->booking);

            return $ticket;
        });
    }

    public function cancel(Ticket $ticket, string $reason, string|int $supplierCharge = '0', string|int $customerCharge = '0', ?string $date = null): Ticket
    {
        $this->authorize('bookings.cancel');

        return DB::transaction(function () use ($ticket, $reason, $supplierCharge, $customerCharge, $date) {
            $ticket = $this->lock($ticket);
            $this->assertIssued($ticket);
            $ticket->forceFill(['status' => TicketStatus::Cancelled])->save();
            $this->event($ticket, TicketEventType::Cancelled, compact('supplierCharge', 'customerCharge'), $this->requireReason($reason), date: $date);
            $this->bookings->refreshStatus($ticket->booking);

            return $ticket;
        });
    }

    public function refund(
        Ticket $ticket, string $reason,
        string|int $supplierRefund = '0', string|int $customerRefund = '0',
        string|int $supplierCharge = '0', string|int $customerCharge = '0', ?string $date = null,
    ): Ticket {
        $this->authorize('bookings.refund');

        return DB::transaction(function () use ($ticket, $reason, $supplierRefund, $customerRefund, $supplierCharge, $customerCharge, $date) {
            $ticket = $this->lock($ticket);
            if (! in_array($ticket->status, [TicketStatus::Issued, TicketStatus::Cancelled], true)) {
                throw new BookingRuleViolation("A {$ticket->status->label()} ticket cannot be refunded.");
            }
            if (Money::compare($customerRefund, $ticket->selling_price) > 0) {
                throw new BookingRuleViolation('Customer refund cannot exceed the ticket selling price.');
            }
            if (Money::compare($supplierRefund, $ticket->purchase_cost) > 0) {
                throw new BookingRuleViolation('Supplier refund cannot exceed the ticket purchase cost.');
            }

            $ticket->forceFill(['status' => TicketStatus::Refunded])->save();
            $this->event($ticket, TicketEventType::Refunded, compact('supplierRefund', 'customerRefund', 'supplierCharge', 'customerCharge'), $this->requireReason($reason), date: $date);
            $this->bookings->refreshStatus($ticket->booking);

            return $ticket;
        });
    }

    /**
     * Exchange for a new ticket number (route/date/fare change). The fare carries over to the new
     * ticket; the difference and fees are recorded as charges on the reissue event.
     *
     * @param  array{ticket_number:string, issue_date?:string, travel_class?:string, baggage_allowance?:?string}  $data
     */
    public function reissue(Ticket $ticket, array $data, array $segments, string $reason, string|int $supplierCharge = '0', string|int $customerCharge = '0'): Ticket
    {
        $this->authorize('bookings.reissue');

        return DB::transaction(function () use ($ticket, $data, $segments, $reason, $supplierCharge, $customerCharge) {
            $old = $this->lock($ticket);
            $this->assertIssued($old);
            $number = $this->normaliseTicketNumber($data['ticket_number']);
            $this->assertTicketNumberFree($number);
            $segments = $this->validatedSegments($segments);

            $new = $old->replicate(['financially_posted_at', 'created_at', 'updated_at']);
            $new->fill([
                'ticket_number' => $number,
                'issue_date' => $data['issue_date'] ?? now()->toDateString(),
                'travel_class' => $data['travel_class'] ?? $old->travel_class,
                'baggage_allowance' => $data['baggage_allowance'] ?? $old->baggage_allowance,
                'original_ticket_id' => $old->id,
                'status' => TicketStatus::Issued,
                'issued_by' => auth()->id(),
            ]);
            $new->save();
            $this->replaceSegments($new, $segments);

            $old->forceFill(['status' => TicketStatus::Reissued])->save();

            $this->event($old, TicketEventType::Reissued, compact('supplierCharge', 'customerCharge'), $this->requireReason($reason), [
                'new_ticket_id' => $new->id, 'new_ticket_number' => $number, 'old_segments' => $this->segmentSnapshot($old),
            ]);
            $this->event($new, TicketEventType::Issued, details: ['reissued_from' => $old->ticket_number] + $this->amountSnapshot($new));
            if ($old->isPosted()) {
                app(TicketPostingService::class)->post($new, authorize: false); // same fare: no new cost, just joins the posted chain
            }
            $this->bookings->refreshStatus($old->booking);

            return $new->load('segments');
        });
    }

    /** Date/flight change on the same ticket number. */
    public function changeDate(Ticket $ticket, array $segments, string $reason, string|int $supplierCharge = '0', string|int $customerCharge = '0'): Ticket
    {
        $this->authorize('bookings.reissue');

        return DB::transaction(function () use ($ticket, $segments, $reason, $supplierCharge, $customerCharge) {
            $ticket = $this->lock($ticket);
            $this->assertIssued($ticket);
            $segments = $this->validatedSegments($segments);
            $before = $this->segmentSnapshot($ticket);
            $this->replaceSegments($ticket, $segments);

            $this->event($ticket, TicketEventType::DateChanged, compact('supplierCharge', 'customerCharge'), $this->requireReason($reason), [
                'segments_before' => $before, 'segments_after' => $this->segmentSnapshot($ticket),
            ]);

            return $ticket->load('segments');
        });
    }

    // ------------------------------------------------------------------ internals

    private function applyAmounts(Ticket $ticket, string|int|float $cost, string|int|float $sell): void
    {
        $cost = Money::round($cost, 3);
        $sell = Money::round($sell, 3);
        if (Money::compare($cost, '0') < 0 || Money::compare($sell, '0') < 0) {
            throw new BookingRuleViolation('Amounts cannot be negative.');
        }

        $costBase = $this->fx->toBase($cost, $ticket->currency, $ticket->issue_date);
        $sellBase = $this->fx->toBase($sell, $ticket->currency, $ticket->issue_date);

        $ticket->fill([
            'purchase_cost' => $cost,
            'selling_price' => $sell,
            'exchange_rate' => $costBase['rate'],
            'purchase_cost_base' => $costBase['base_amount'],
            'selling_price_base' => $sellBase['base_amount'],
            'profit_base' => Money::round(Money::sub($sellBase['base_amount'], $costBase['base_amount']), 3),
        ]);
    }

    /** @param array{supplierCharge?:string|int, customerCharge?:string|int, supplierRefund?:string|int, customerRefund?:string|int} $amounts */
    private function event(Ticket $ticket, TicketEventType $type, array $amounts = [], ?string $reason = null, array $details = [], ?string $date = null): TicketEvent
    {
        $map = ['supplierCharge' => 'supplier_charge', 'customerCharge' => 'customer_charge', 'supplierRefund' => 'supplier_refund', 'customerRefund' => 'customer_refund'];
        $row = ['booking_id' => $ticket->booking_id, 'ticket_id' => $ticket->id, 'type' => $type, 'reason' => $reason, 'details' => $details ?: null, 'user_id' => auth()->id()];

        $hasAmounts = false;
        foreach ($map as $in => $column) {
            $value = Money::round($amounts[$in] ?? '0', 3);
            if (Money::compare($value, '0') < 0) {
                throw new BookingRuleViolation('Charges and refunds cannot be negative.');
            }
            $row[$column] = $value;
            $hasAmounts = $hasAmounts || Money::compare($value, '0') > 0;
        }

        if ($hasAmounts) {
            $when = $date ?? now()->toDateString();
            $row['currency'] = $ticket->currency;
            $row['exchange_rate'] = $this->fx->rateFor($ticket->currency, $when);
            foreach ($map as $column) {
                $row["{$column}_base"] = $this->fx->toBase($row[$column], $ticket->currency, $when)['base_amount'];
            }
        }

        $event = TicketEvent::create($row);
        if ($ticket->isPosted()) {
            app(TicketPostingService::class)->postEvent($event); // supplier side posts as it happens
        }

        return $event;
    }

    /** @return list<array> */
    private function validatedSegments(array $segments): array
    {
        $segments = array_values(array_filter($segments, fn ($s) => ! empty($s['departure_airport_id']) || ! empty($s['flight_number'])));
        if (! $segments) {
            throw new BookingRuleViolation('Add at least one flight segment.');
        }

        $previousDeparture = null;
        foreach ($segments as $i => &$s) {
            $n = $i + 1;
            foreach (['airline_id', 'flight_number', 'departure_airport_id', 'arrival_airport_id', 'departure_at', 'arrival_at'] as $field) {
                if (empty($s[$field])) {
                    throw new BookingRuleViolation("Segment {$n}: {$field} is required.");
                }
            }
            $s['flight_number'] = strtoupper(preg_replace('/\s+/', '', $s['flight_number']));
            if (! preg_match('/^[A-Z0-9]{2,8}$/', $s['flight_number'])) {
                throw new BookingRuleViolation("Segment {$n}: invalid flight number.");
            }
            $this->assertAirline((int) $s['airline_id']);
            $from = Airport::where('is_active', true)->find($s['departure_airport_id']) ?? throw new BookingRuleViolation("Segment {$n}: invalid departure airport.");
            $to = Airport::where('is_active', true)->find($s['arrival_airport_id']) ?? throw new BookingRuleViolation("Segment {$n}: invalid arrival airport.");
            if ($from->id === $to->id) {
                throw new BookingRuleViolation("Segment {$n}: departure and arrival airports must differ.");
            }

            // Times are local to each airport; compare as real instants.
            $dep = Carbon::parse($s['departure_at'], $from->timezone)->utc();
            $arr = Carbon::parse($s['arrival_at'], $to->timezone)->utc();
            if ($arr->lte($dep)) {
                throw new BookingRuleViolation("Segment {$n}: arrival must be after departure (local times).");
            }
            if ($previousDeparture && $dep->lt($previousDeparture)) {
                throw new BookingRuleViolation("Segment {$n}: segments must be in travel order.");
            }
            $previousDeparture = $dep;
            $s['sequence'] = $n;
            $s['booking_class'] = isset($s['booking_class']) ? strtoupper(trim((string) $s['booking_class'])) ?: null : null;
            $s['_airports'] = [$from, $to];
        }

        return $segments;
    }

    private function replaceSegments(Ticket $ticket, array $segments): void
    {
        $ticket->segments()->delete();
        foreach ($segments as $s) {
            [$from, $to] = $s['_airports'];
            $ticket->segments()->create(Arr::only($s, (new TicketSegment)->getFillable()));
            $this->usage->recordUsage($from);
            $this->usage->recordUsage($to);
            $this->usage->recordUsage(Airline::find($s['airline_id']));
        }
        $ticket->unsetRelation('segments');
    }

    private function segmentSnapshot(Ticket $ticket): array
    {
        return $ticket->segments()->with(['departureAirport', 'arrivalAirport', 'airline'])->get()->map(fn (TicketSegment $s) => [
            'flight' => ($s->airline->iata_code ?? '').$s->flight_number,
            'from' => $s->departureAirport->iata_code,
            'to' => $s->arrivalAirport->iata_code,
            'departure_at' => $s->departure_at->format('Y-m-d H:i'),
            'arrival_at' => $s->arrival_at->format('Y-m-d H:i'),
        ])->all();
    }

    private function amountSnapshot(Ticket $t): array
    {
        return [
            'currency' => $t->currency, 'exchange_rate' => $t->exchange_rate,
            'purchase_cost' => $t->purchase_cost, 'selling_price' => $t->selling_price, 'profit_base' => $t->profit_base,
        ];
    }

    public function normaliseTicketNumber(string $number): string
    {
        $digits = preg_replace('/[\s\-]/', '', $number);
        if (! preg_match('/^\d{10,15}$/', $digits)) {
            throw new BookingRuleViolation('Ticket number must be 10–15 digits (e.g. 910-1234567890).');
        }

        return $digits;
    }

    private function assertTicketNumberFree(string $number): void
    {
        if (Ticket::where('ticket_number', $number)->where('status', '!=', TicketStatus::Void)->lockForUpdate()->exists()) {
            throw new BookingRuleViolation("Ticket number {$number} is already recorded.");
        }
    }

    private function assertPassengerOnBooking(Booking $booking, int $passengerId): BookingPassenger
    {
        return BookingPassenger::where('booking_id', $booking->id)->find($passengerId)
            ?? throw new BookingRuleViolation('Select a passenger on this booking.');
    }

    private function assertAirline(int $id): void
    {
        if (! Airline::where('is_active', true)->whereKey($id)->exists()) {
            throw new BookingRuleViolation('Select a valid airline.');
        }
    }

    private function assertIssued(Ticket $ticket): void
    {
        if ($ticket->status !== TicketStatus::Issued) {
            throw new BookingRuleViolation("This ticket is {$ticket->status->label()} and can no longer be changed.");
        }
    }

    private function lock(Ticket $ticket): Ticket
    {
        return Ticket::lockForUpdate()->findOrFail($ticket->id);
    }

    private function requireReason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new BookingRuleViolation('A reason is required.');
        }

        return mb_substr($reason, 0, 255);
    }

    private function plain(array $values): array
    {
        return array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : ($v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v), $values);
    }

    private function authorize(string $permission): void
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
