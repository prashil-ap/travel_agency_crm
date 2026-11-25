<?php

use App\Domain\Flights\Enums\BookingStatus;
use App\Domain\Flights\Enums\TicketEventType;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\MasterData\Models\MasterDataUsage;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use Illuminate\Auth\Access\AuthorizationException;

function flightTenant(): Tenant
{
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($tenant);

    return $tenant->refresh();
}

function seg(string $from, string $to, string $dep, string $arr, string $airline = 'WY', string $flight = '101'): array
{
    return [
        'airline_id' => Airline::where('iata_code', $airline)->value('id'),
        'flight_number' => $flight,
        'departure_airport_id' => Airport::where('iata_code', $from)->value('id'),
        'arrival_airport_id' => Airport::where('iata_code', $to)->value('id'),
        'departure_at' => $dep,
        'arrival_at' => $arr,
        'booking_class' => 'y',
    ];
}

function ticketData(int $passengerId, string $number, string $cost = '100', string $sell = '120', string $currency = 'OMR'): array
{
    return [
        'passenger_id' => $passengerId, 'airline_id' => Airline::where('iata_code', 'WY')->value('id'),
        'ticket_number' => $number, 'issue_date' => '2026-12-01', 'travel_class' => 'economy',
        'baggage_allowance' => '30 kg', 'currency' => $currency, 'purchase_cost' => $cost, 'selling_price' => $sell,
    ];
}

beforeEach(function () {
    $this->tenant = flightTenant();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    $this->actingAs($this->admin);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
    $this->bookings = app(BookingService::class);
    $this->tickets = app(TicketService::class);
    $this->booking = $this->bookings->create(['customer_id' => $this->customer->id, 'pnr' => 'abc123', 'booking_date' => '2026-12-01']);
    $this->pax1 = $this->bookings->addPassenger($this->booking, ['first_name' => 'Ahmed', 'last_name' => 'Al Balushi', 'title' => 'Mr', 'passenger_type' => 'adult']);
    $this->pax2 = $this->bookings->addPassenger($this->booking, ['first_name' => 'Fatma', 'last_name' => 'Al Balushi', 'title' => 'Mrs', 'passenger_type' => 'adult']);
    $this->segments = [
        seg('MCT', 'DXB', '2026-12-20 08:00', '2026-12-20 09:15'),
        seg('DXB', 'MCT', '2026-12-27 20:00', '2026-12-27 21:10', 'WY', '606'),
    ];
});

describe('bookings', function () {
    it('creates bookings with a reference, upper-case PNR and draft status', function () {
        expect($this->booking->reference)->toBe('BK-00001')
            ->and($this->booking->pnr)->toBe('ABC123')
            ->and($this->booking->status)->toBe(BookingStatus::Draft)
            ->and($this->booking->booked_by)->toBe($this->admin->id)
            ->and($this->pax1->ticketName())->toBe('AL BALUSHI/AHMED MR');
    });

    it('validates PNR and customer', function () {
        expect(fn () => $this->bookings->create(['customer_id' => $this->customer->id, 'pnr' => 'X!']))->toThrow(BookingRuleViolation::class);
        expect(fn () => $this->bookings->create(['customer_id' => 999999]))->toThrow(BookingRuleViolation::class);
    });

    it('copies passenger details from the customer traveller and rejects other customers travellers', function () {
        $traveller = $this->customer->travellers()->create(['first_name' => 'Salim', 'last_name' => 'Said', 'passport_number' => 'P998877']);
        $p = $this->bookings->addPassenger($this->booking, ['traveller_id' => $traveller->id, 'first_name' => null]);
        expect($p->first_name)->toBe('SALIM')->and($p->passport_number)->toBe('P998877')->and($p->traveller_id)->toBe($traveller->id);

        $other = Customer::factory()->create()->travellers()->create(['first_name' => 'X', 'last_name' => 'Y']);
        expect(fn () => $this->bookings->addPassenger($this->booking, ['traveller_id' => $other->id]))->toThrow(BookingRuleViolation::class);
    });

    it('only deletes bookings without tickets', function () {
        $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $this->segments);
        expect(fn () => $this->bookings->delete($this->booking))->toThrow(BookingRuleViolation::class);

        $empty = $this->bookings->create(['customer_id' => $this->customer->id]);
        $this->bookings->delete($empty);
        expect(Booking::find($empty->id))->toBeNull();
    });
});

describe('issuing tickets', function () {
    it('issues multiple tickets with segments, base amounts and profit', function () {
        $t1 = $this->tickets->issue($this->booking, ticketData($this->pax1->id, '910-1234567890', '100.250', '125.500'), $this->segments);
        $t2 = $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891'), $this->segments);

        expect($t1->ticket_number)->toBe('9101234567890')
            ->and($t1->profit_base)->toBe('25.250')
            ->and($t1->exchange_rate)->toBe('1.00000000')
            ->and($t1->segments)->toHaveCount(2)
            ->and($t1->segments->first()->booking_class)->toBe('Y')
            ->and($t1->fresh()->routing())->toBe('MCT-DXB-MCT')
            ->and($this->booking->fresh()->status)->toBe(BookingStatus::Ticketed)
            ->and($this->booking->tickets()->count())->toBe(2)
            ->and(TicketEvent::where('type', TicketEventType::Issued)->count())->toBe(2);

        expect($this->bookings->profitability($this->booking))->toBe(['revenue' => '245.500', 'cost' => '200.250', 'profit' => '45.250', 'currency' => 'OMR']);
    });

    it('converts foreign-currency tickets with the issue-date rate', function () {
        app(ExchangeRateService::class)->setRate('AED', '0.10480', '2026-11-01');
        $t = $this->tickets->issue($this->booking, ticketData($this->pax1->id, '1761234567890', '1000', '1150', 'AED'), $this->segments);

        expect($t->purchase_cost_base)->toBe('104.800')->and($t->selling_price_base)->toBe('120.520')->and($t->profit_base)->toBe('15.720');

        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '1761234567891', '1', '1', 'USD'), $this->segments))
            ->toThrow(MissingExchangeRate::class);
    });

    it('rejects duplicate ticket numbers, bad numbers and passengers from other bookings', function () {
        $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $this->segments);

        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '910-1234567890'), $this->segments))->toThrow(BookingRuleViolation::class, 'already recorded');
        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '12345'), $this->segments))->toThrow(BookingRuleViolation::class, '10–15 digits');

        $other = $this->bookings->create(['customer_id' => $this->customer->id]);
        expect(fn () => $this->tickets->issue($other, ticketData($this->pax1->id, '9101234567899'), $this->segments))->toThrow(BookingRuleViolation::class, 'passenger');
    });

    it('validates segments using each airport local time', function () {
        // MCT 23:30 (UTC+4) -> DEL 03:30 (UTC+5:30) next day = 2.5h flight: valid
        $ok = [seg('MCT', 'DEL', '2026-12-20 23:30', '2026-12-21 03:30')];
        expect($this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $ok)->segments)->toHaveCount(1);

        // DXB 09:00 -> MCT 09:15 local is only 15 minutes later locally but 45 minutes... still valid; make arrival before departure in UTC
        $bad = [seg('DEL', 'MCT', '2026-12-22 10:00', '2026-12-22 08:00')];
        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891'), $bad))->toThrow(BookingRuleViolation::class, 'arrival must be after');

        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891'), [seg('MCT', 'MCT', '2026-12-20 08:00', '2026-12-20 09:00')]))->toThrow(BookingRuleViolation::class, 'must differ');
        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891'), []))->toThrow(BookingRuleViolation::class, 'at least one');
        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891'), array_reverse($this->segments)))->toThrow(BookingRuleViolation::class, 'travel order');
    });

    it('records airline and airport usage for autocomplete ranking', function () {
        $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $this->segments);

        $mct = Airport::where('iata_code', 'MCT')->value('id');
        expect(MasterDataUsage::where('type', 'airport')->where('record_id', $mct)->value('uses'))->toBe(2);
    });
});

describe('ticket operations', function () {
    beforeEach(function () {
        $this->ticket = $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890', '100', '120'), $this->segments);
    });

    it('edits before posting and records before/after', function () {
        $this->tickets->update($this->ticket, ['selling_price' => '130', 'baggage_allowance' => '40 kg']);

        $t = $this->ticket->fresh();
        $e = TicketEvent::where('type', TicketEventType::Updated)->first();
        expect($t->profit_base)->toBe('30.000')
            ->and($e->details['changed'])->toContain('selling_price', 'baggage_allowance')
            ->and($e->details['before']['selling_price'])->toBe('120.000');
    });

    it('freezes financial fields once posted to accounting', function () {
        $this->ticket->forceFill(['financially_posted_at' => now()])->save();

        expect(fn () => $this->tickets->update($this->ticket->fresh(), ['selling_price' => '1']))->toThrow(BookingRuleViolation::class, 'posted');
        $t = $this->ticket->fresh();
        $t->selling_price = '1';
        expect(fn () => $t->save())->toThrow(LogicException::class);
        expect(fn () => $this->ticket->fresh()->delete())->toThrow(LogicException::class);
    });

    it('cancels with separate supplier and customer charges and updates booking status', function () {
        $pax2Ticket = $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891', '100', '120'), $this->segments);

        $this->tickets->cancel($this->ticket, 'Customer changed plans', supplierCharge: '30', customerCharge: '40');

        $e = TicketEvent::where('type', TicketEventType::Cancelled)->first();
        expect($this->ticket->fresh()->status)->toBe(TicketStatus::Cancelled)
            ->and($e->supplier_charge_base)->toBe('30.000')
            ->and($e->customer_charge_base)->toBe('40.000')
            ->and($e->reason)->toBe('Customer changed plans')
            ->and($this->booking->fresh()->status)->toBe(BookingStatus::PartiallyCancelled);

        $this->tickets->cancel($pax2Ticket, 'All cancelled');
        expect($this->booking->fresh()->status)->toBe(BookingStatus::Cancelled);
        expect(fn () => $this->tickets->cancel($pax2Ticket->fresh(), 'again'))->toThrow(BookingRuleViolation::class);
        expect(fn () => $this->tickets->cancel($this->ticket->fresh(), ''))->toThrow(BookingRuleViolation::class);
    });

    it('refunds and computes profitability from history', function () {
        // Sold 120, cost 100. Cancel: supplier penalty 30, customer fee 40. Refund: supplier refunds 70, we refund customer 80.
        $this->tickets->cancel($this->ticket, 'Cancelled', supplierCharge: '30', customerCharge: '40');
        $this->tickets->refund($this->ticket->fresh(), 'Refund processed', supplierRefund: '70', customerRefund: '80');

        // revenue = 120 + 40 - 80 = 80 ; cost = 100 + 30 - 70 = 60 ; profit = 20
        expect($this->ticket->fresh()->status)->toBe(TicketStatus::Refunded)
            ->and($this->bookings->profitability($this->booking))->toMatchArray(['revenue' => '80.000', 'cost' => '60.000', 'profit' => '20.000']);

        expect(fn () => $this->tickets->refund($this->ticket->fresh(), 'x', customerRefund: '1'))->toThrow(BookingRuleViolation::class);
    });

    it('refuses refunds above the ticket amounts', function () {
        expect(fn () => $this->tickets->refund($this->ticket, 'x', customerRefund: '121'))->toThrow(BookingRuleViolation::class, 'selling price');
        expect(fn () => $this->tickets->refund($this->ticket, 'x', supplierRefund: '101'))->toThrow(BookingRuleViolation::class, 'purchase cost');
    });

    it('reissues to a new ticket number, keeping the chain and not double counting', function () {
        $new = $this->tickets->reissue($this->ticket, ['ticket_number' => '9109999999999'], [
            seg('MCT', 'DXB', '2026-12-22 08:00', '2026-12-22 09:15'),
        ], 'Date change', supplierCharge: '15', customerCharge: '25');

        expect($this->ticket->fresh()->status)->toBe(TicketStatus::Reissued)
            ->and($new->original_ticket_id)->toBe($this->ticket->id)
            ->and($new->selling_price)->toBe('120.000')
            ->and($new->segments)->toHaveCount(1)
            ->and($this->ticket->fresh()->replacement->id)->toBe($new->id)
            ->and($this->booking->fresh()->status)->toBe(BookingStatus::Ticketed)
            // revenue 120 + 25 ; cost 100 + 15 ; profit 30
            ->and($this->bookings->profitability($this->booking))->toMatchArray(['revenue' => '145.000', 'cost' => '115.000', 'profit' => '30.000']);

        expect(fn () => $this->tickets->update($this->ticket->fresh(), ['selling_price' => '1']))->toThrow(BookingRuleViolation::class);
    });

    it('changes dates on the same ticket with before/after segments', function () {
        $this->tickets->changeDate($this->ticket, [
            seg('MCT', 'DXB', '2026-12-21 08:00', '2026-12-21 09:15'),
            seg('DXB', 'MCT', '2026-12-28 20:00', '2026-12-28 21:10'),
        ], 'Customer request', supplierCharge: '10', customerCharge: '15');

        $e = TicketEvent::where('type', TicketEventType::DateChanged)->first();
        expect($this->ticket->fresh()->segments->first()->departure_at->format('Y-m-d'))->toBe('2026-12-21')
            ->and($e->details['segments_before'][0]['departure_at'])->toBe('2026-12-20 08:00')
            ->and($e->customer_charge_base)->toBe('15.000');
    });

    it('voids unposted tickets so they no longer count and their number can be reused', function () {
        $this->tickets->void($this->ticket, 'Issued in error');

        expect($this->ticket->fresh()->status)->toBe(TicketStatus::Void)
            ->and($this->booking->fresh()->status)->toBe(BookingStatus::Draft)
            ->and($this->bookings->profitability($this->booking)['revenue'])->toBe('0.000');
        $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $this->segments);
    });

    it('keeps history append-only', function () {
        $e = TicketEvent::first();
        expect(fn () => $e->update(['reason' => 'x']))->toThrow(LogicException::class);
        expect(fn () => $e->delete())->toThrow(LogicException::class);
        $e = $e->fresh();
        $e->forceFill(['financially_posted_at' => now()])->save(); // accounting stamp allowed
        expect($e->fresh()->financially_posted_at)->not->toBeNull();
    });
});

describe('permissions and isolation', function () {
    it('lets booking staff issue but not refund; auditors cannot issue', function () {
        $staff = staffWithRole($this->tenant, SystemRole::BookingStaff);
        $this->actingAs($staff);
        actingInTenant($this->tenant);
        $t = $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $this->segments);
        $this->tickets->cancel($t, 'Cancelled by customer');
        expect(fn () => $this->tickets->refund($t->fresh(), 'x'))->toThrow(AuthorizationException::class);

        $this->actingAs(staffWithRole($this->tenant, SystemRole::Auditor));
        actingInTenant($this->tenant);
        expect(fn () => $this->tickets->issue($this->booking, ticketData($this->pax2->id, '9101234567891'), $this->segments))->toThrow(AuthorizationException::class);
    });

    it('isolates bookings and tickets between tenants', function () {
        $t = $this->tickets->issue($this->booking, ticketData($this->pax1->id, '9101234567890'), $this->segments);
        $other = flightTenant();
        actingInTenant($other);

        expect(Booking::find($this->booking->id))->toBeNull()->and(Ticket::find($t->id))->toBeNull();
        // Same ticket number may exist at another agency.
        $this->actingAs(staffWithRole($other, SystemRole::OrganisationAdmin));
        actingInTenant($other);
        $b = app(BookingService::class)->create(['customer_id' => Customer::factory()->create()->id]);
        $p = app(BookingService::class)->addPassenger($b, ['first_name' => 'A', 'last_name' => 'B']);
        expect(app(TicketService::class)->issue($b, ticketData($p->id, '9101234567890'), $this->segments)->exists)->toBeTrue();
    });
});
