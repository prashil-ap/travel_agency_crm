<?php

namespace App\Domain\Flights\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Flights\Enums\BookingStatus;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\BookingPassenger;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Traveller;
use App\Domain\Shared\Money\Money;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class BookingService
{
    public function __construct(
        private DocumentNumberer $numbers,
        private AuditLogger $audit,
        private TenantContext $context,
    ) {}

    /** @param array{customer_id:int, supplier_id?:?int, pnr?:?string, booking_date?:string, type?:string, trip_type?:string, notes?:?string} $data */
    public function create(array $data): Booking
    {
        $this->authorize('bookings.create');

        $customer = Customer::find($data['customer_id']) ?? throw new BookingRuleViolation('Select a valid customer.');
        if ($customer->status !== PartyStatus::Active) {
            throw new BookingRuleViolation('This customer is inactive.');
        }
        $this->assertPnr($data['pnr'] ?? null);

        return DB::transaction(function () use ($data) {
            $booking = new Booking(Arr::only($data, ['customer_id', 'supplier_id', 'pnr', 'booking_date', 'type', 'trip_type', 'notes']));
            $booking->booking_date ??= now()->toDateString();
            $booking->reference = $this->numbers->next('booking');
            $booking->booked_by = auth()->id();
            $booking->status = BookingStatus::Draft;
            $booking->save();

            $this->audit->log('booking.created', $booking, null, ['reference' => $booking->reference, 'customer_id' => $booking->customer_id]);

            return $booking;
        });
    }

    public function update(Booking $booking, array $data): Booking
    {
        $this->authorize('bookings.update');
        $this->assertPnr($data['pnr'] ?? $booking->pnr);

        $data = Arr::only($data, ['pnr', 'supplier_id', 'booking_date', 'trip_type', 'notes', 'customer_id']);
        if (isset($data['customer_id']) && (int) $data['customer_id'] !== $booking->customer_id && $booking->tickets()->exists()) {
            throw new BookingRuleViolation('The customer cannot be changed after tickets are issued.');
        }

        $before = $booking->only(array_keys($data));
        $booking->fill($data)->save();
        $changes = array_diff_key($booking->getChanges(), ['updated_at' => 1]);
        if ($changes) {
            $this->audit->log('booking.updated', $booking, array_intersect_key($before, $changes), $changes);
        }

        return $booking;
    }

    /** Add a passenger, optionally copying details from one of the customer's saved travellers. */
    public function addPassenger(Booking $booking, array $data): BookingPassenger
    {
        $this->authorize('bookings.update');

        if (! empty($data['traveller_id'])) {
            $traveller = Traveller::where('customer_id', $booking->customer_id)->find($data['traveller_id'])
                ?? throw new BookingRuleViolation('That traveller does not belong to this customer.');
            // Values typed on the form win; blanks fall back to the saved traveller.
            $data = array_filter($data, fn ($v) => $v !== null && $v !== '') + [
                'title' => $traveller->title, 'first_name' => $traveller->first_name, 'last_name' => $traveller->last_name,
                'date_of_birth' => $traveller->date_of_birth, 'nationality' => $traveller->nationality,
                'passport_number' => $traveller->passport_number, 'passport_expiry' => $traveller->passport_expiry,
                'phone' => $traveller->phone, 'email' => $traveller->email,
            ];
        }
        if (empty($data['first_name']) || empty($data['last_name'])) {
            throw new BookingRuleViolation('Passenger first and last name are required.');
        }

        $passenger = $booking->passengers()->create(Arr::only($data, (new BookingPassenger)->getFillable()));
        $this->audit->log('booking.passenger_added', $booking, null, ['passenger_id' => $passenger->id, 'name' => $passenger->ticketName()]);

        return $passenger;
    }

    public function removePassenger(BookingPassenger $passenger): void
    {
        $this->authorize('bookings.update');
        if ($passenger->tickets()->exists()) {
            throw new BookingRuleViolation('This passenger has tickets and cannot be removed.');
        }
        $this->audit->log('booking.passenger_removed', $passenger->booking, ['passenger_id' => $passenger->id, 'name' => $passenger->ticketName()]);
        $passenger->delete();
    }

    public function delete(Booking $booking): void
    {
        $this->authorize('bookings.delete');
        if ($booking->tickets()->exists()) {
            throw new BookingRuleViolation('Bookings with tickets cannot be deleted; cancel or void the tickets instead.');
        }
        $this->audit->log('booking.deleted', $booking, ['reference' => $booking->reference]);
        $booking->delete();
    }

    /** Derive booking status from its tickets (reissued tickets are replaced, void ones ignored). */
    public function refreshStatus(Booking $booking): void
    {
        $statuses = $booking->tickets()->whereNotIn('status', [TicketStatus::Reissued, TicketStatus::Void])->pluck('status')
            ->map(fn ($s) => $s instanceof TicketStatus ? $s : TicketStatus::from($s));

        $status = match (true) {
            $statuses->isEmpty() => BookingStatus::Draft,
            $statuses->every(fn ($s) => $s === TicketStatus::Issued) => BookingStatus::Ticketed,
            $statuses->contains(TicketStatus::Issued) => BookingStatus::PartiallyCancelled,
            default => BookingStatus::Cancelled,
        };

        if ($booking->status !== $status) {
            $booking->forceFill(['status' => $status])->save();
        }
    }

    /**
     * Profitability in base currency, derived from tickets and their history:
     *   revenue = selling price of counted tickets + customer charges − customer refunds
     *   cost    = purchase cost of counted tickets + supplier charges − supplier refunds
     * Counted tickets exclude void tickets and tickets replaced by a reissue (the replacement
     * carries the fare forward), so nothing is double counted.
     *
     * @return array{revenue:string, cost:string, profit:string, currency:string}
     */
    public function profitability(Booking $booking): array
    {
        $tickets = $booking->tickets()->whereNotIn('status', [TicketStatus::Reissued, TicketStatus::Void])
            ->get(['selling_price_base', 'purchase_cost_base']);
        $events = TicketEvent::where('booking_id', $booking->id)->get();

        $revenue = Money::sub(
            Money::add('0', ...$tickets->pluck('selling_price_base')->all(), ...$events->pluck('customer_charge_base')->all()),
            Money::add('0', ...$events->pluck('customer_refund_base')->all()),
        );
        $cost = Money::sub(
            Money::add('0', ...$tickets->pluck('purchase_cost_base')->all(), ...$events->pluck('supplier_charge_base')->all()),
            Money::add('0', ...$events->pluck('supplier_refund_base')->all()),
        );

        return [
            'revenue' => Money::round($revenue, 3),
            'cost' => Money::round($cost, 3),
            'profit' => Money::round(Money::sub($revenue, $cost), 3),
            'currency' => $this->context->getOrFail()->base_currency,
        ];
    }

    private function assertPnr(?string $pnr): void
    {
        if ($pnr !== null && $pnr !== '' && ! preg_match('/^[A-Za-z0-9]{5,8}$/', trim($pnr))) {
            throw new BookingRuleViolation('PNR must be 5–8 letters or digits.');
        }
    }

    private function authorize(string $permission): void
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
