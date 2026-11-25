<?php

use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Resources\Bookings\Pages\CreateBooking;
use App\Filament\App\Resources\Bookings\Pages\ViewBooking;
use App\Filament\App\Resources\Bookings\RelationManagers\PassengersRelationManager;
use App\Filament\App\Resources\Bookings\RelationManagers\TicketsRelationManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->staff = staffWithRole($this->tenant, SystemRole::BookingStaff);

    $this->actingAs($this->staff);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
});

function screenSegment(string $from = 'MCT', string $to = 'DOH'): array
{
    return [
        'airline_id' => Airline::where('iata_code', 'WY')->value('id'), 'flight_number' => 'WY661',
        'departure_airport_id' => Airport::where('iata_code', $from)->value('id'),
        'arrival_airport_id' => Airport::where('iata_code', $to)->value('id'),
        'departure_at' => '2026-12-20 10:00', 'arrival_at' => '2026-12-20 11:00', 'booking_class' => 'Y',
    ];
}

it('creates a booking from the form', function () {
    Livewire::test(CreateBooking::class)
        ->fillForm(['customer_id' => $this->customer->id, 'pnr' => 'qwe123', 'booking_date' => '2026-12-01', 'type' => 'flight', 'trip_type' => 'one_way'])
        ->call('create')->assertHasNoFormErrors();

    expect(Booking::where('pnr', 'QWE123')->value('reference'))->toBe('BK-00001');
});

it('adds passengers and issues a ticket through the booking page', function () {
    $booking = app(BookingService::class)->create(['customer_id' => $this->customer->id]);

    Livewire::test(PassengersRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewBooking::class])
        ->callAction(TestAction::make('addPassenger')->table(), data: ['passenger_type' => 'adult', 'title' => 'Mr', 'first_name' => 'Khalid', 'last_name' => 'Hinai']);
    $pax = $booking->passengers()->firstOrFail();

    Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewBooking::class])
        ->callAction(TestAction::make('issue')->table(), data: [
            'passenger_id' => $pax->id, 'airline_id' => Airline::where('iata_code', 'WY')->value('id'),
            'ticket_number' => '910 5555555555', 'issue_date' => now()->toDateString(), 'travel_class' => 'economy',
            'currency' => 'OMR', 'purchase_cost' => '80', 'selling_price' => '95',
            'segments' => [screenSegment()],
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Ticket added');

    $ticket = Ticket::firstOrFail();
    expect($ticket->ticket_number)->toBe('9105555555555')->and($ticket->profit_base)->toBe('15.000')->and($ticket->segments)->toHaveCount(1);
});

it('cancels a ticket through the action and hides refund from booking staff', function () {
    $booking = app(BookingService::class)->create(['customer_id' => $this->customer->id]);
    $pax = app(BookingService::class)->addPassenger($booking, ['first_name' => 'A', 'last_name' => 'B']);
    $ticket = app(TicketService::class)->issue($booking, [
        'passenger_id' => $pax->id, 'airline_id' => Airline::where('iata_code', 'WY')->value('id'), 'ticket_number' => '9106666666666',
        'purchase_cost' => '50', 'selling_price' => '60',
    ], [screenSegment()]);

    Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewBooking::class])
        ->assertTableActionHidden('refund', $ticket)
        ->callTableAction('cancel', $ticket, data: ['reason' => 'No show', 'supplier_charge' => '10', 'customer_charge' => '15']);

    expect($ticket->fresh()->status)->toBe(TicketStatus::Cancelled);
});

it('shows a clear message for business rule errors instead of failing', function () {
    $booking = app(BookingService::class)->create(['customer_id' => $this->customer->id]);
    $pax = app(BookingService::class)->addPassenger($booking, ['first_name' => 'A', 'last_name' => 'B']);

    Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $booking, 'pageClass' => ViewBooking::class])
        ->callAction(TestAction::make('issue')->table(), data: [
            'passenger_id' => $pax->id, 'airline_id' => Airline::where('iata_code', 'WY')->value('id'),
            'ticket_number' => '9107777777777', 'issue_date' => now()->toDateString(), 'travel_class' => 'economy',
            'currency' => 'OMR', 'purchase_cost' => '50', 'selling_price' => '60',
            'segments' => [screenSegment('MCT', 'MCT')],
        ])
        ->assertNotified('Not saved');

    expect(Ticket::count())->toBe(0);
});

it('renders list and view pages and blocks other tenants by URL', function () {
    $booking = app(BookingService::class)->create(['customer_id' => $this->customer->id, 'pnr' => 'ZXC987']);

    $this->get("/app/{$this->tenant->slug}/bookings")->assertOk()->assertSee('ZXC987');
    $this->get("/app/{$this->tenant->slug}/bookings/{$booking->id}")->assertOk()->assertSee($booking->reference)->assertSee('Profitability');

    $other = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($other, Plan::factory()->create(), BillingInterval::Monthly);
    $this->actingAs(staffWithRole($other->refresh(), SystemRole::OrganisationAdmin))
        ->get("/app/{$other->slug}/bookings/{$booking->id}")->assertNotFound();
});

it('denies the bookings screen to users without bookings.view', function () {
    $this->actingAs(memberOf($this->tenant))->get("/app/{$this->tenant->slug}/bookings")->assertForbidden();
});
