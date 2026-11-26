<?php

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Services\BookingProfitability;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Flights\Services\TicketPostingService;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Resources\Bookings\Pages\ViewBooking;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    $this->actingAs($this->admin);
    postWithoutVerification($this->tenant);

    $this->supplier = Supplier::factory()->create();
    $this->customer = Customer::factory()->create();
    $this->tickets = app(TicketService::class);
    $this->poster = app(TicketPostingService::class);
    $this->booking = tfBooking($this->customer, $this->supplier);
});

function tfBooking(Customer $customer, ?Supplier $supplier, string $type = 'flight'): Booking
{
    $b = app(BookingService::class)->create(['customer_id' => $customer->id, 'supplier_id' => $supplier?->id, 'type' => $type, 'pnr' => 'TF'.random_int(1000, 9999), 'booking_date' => now()->toDateString()]);
    app(BookingService::class)->addPassenger($b, ['first_name' => 'Salim', 'last_name' => 'Rawahi', 'title' => 'Mr', 'passenger_type' => 'adult']);

    return $b->fresh();
}

function tfTicket(Booking $booking, string $number, string $cost = '100', string $sell = '130'): Ticket
{
    $wy = Airline::where('iata_code', 'WY')->value('id');
    $ap = fn ($c) => Airport::where('iata_code', $c)->value('id');

    return app(TicketService::class)->issue($booking, [
        'passenger_id' => $booking->passengers()->value('id'), 'airline_id' => $wy, 'ticket_number' => $number,
        'issue_date' => now()->toDateString(), 'currency' => 'OMR', 'purchase_cost' => $cost, 'selling_price' => $sell,
    ], [tfSeg($wy, $ap)]);
}

function tfSeg($wy, $ap, string $day = '+20 days'): array
{
    $d = now()->modify($day)->format('Y-m-d');

    return ['airline_id' => $wy, 'flight_number' => 'WY611', 'departure_airport_id' => $ap('MCT'), 'arrival_airport_id' => $ap('DXB'),
        'departure_at' => "{$d} 08:00", 'arrival_at' => "{$d} 09:10"];
}

function tfBal(string $code): string
{
    return app(LedgerService::class)->balance(Account::where('code', $code)->firstOrFail());
}

it('posts the ticket purchase to cost and the booking supplier, then freezes the ticket', function () {
    $t = tfTicket($this->booking, '9101111111111');
    expect($this->poster->post($t))->toBe(1);

    $t->refresh();
    expect($t->isPosted())->toBeTrue()->and($t->journalEntry->idempotency_key)->toBe("ticket:{$t->id}")
        ->and(tfBal('5100'))->toBe('100.000')->and(tfBal('2100'))->toBe('100.000');
    expect($t->journalEntry->lines()->where('account_id', Account::where('code', '2100')->value('id'))->value('party_id'))->toBe($this->supplier->id);

    expect($this->poster->post($t))->toBe(0); // idempotent
    expect(fn () => $this->tickets->update($t, ['purchase_cost' => '90', 'selling_price' => '130']))->toThrow(Exception::class);
    expect(fn () => $this->tickets->void($t, 'oops'))->toThrow(Exception::class, 'Posted tickets cannot be voided');
});

it('uses dummy ticket costs for dummy ticket bookings', function () {
    $b = tfBooking($this->customer, $this->supplier, 'dummy_ticket');
    $this->poster->post(tfTicket($b, '9102222222222', '3', '15'));
    expect(tfBal('5110'))->toBe('3.000')->and(tfBal('5100'))->toBe('0.000');
});

it('requires a supplier, permission and the accounting module', function () {
    $b = tfBooking($this->customer, null);
    $t = tfTicket($b, '9103333333333');
    expect(fn () => $this->poster->post($t))->toThrow(PostingRejected::class, 'Set the supplier');

    $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
    expect(fn () => $this->poster->post($t))->toThrow(AuthorizationException::class);
});

it('posts supplier cancellation charges and refunds as they happen once a ticket is posted', function () {
    $t = tfTicket($this->booking, '9104444444444', '100', '130');
    $this->poster->post($t);

    $this->tickets->cancel($t->fresh(), 'Customer cancelled', supplierCharge: '25', customerCharge: '35');
    expect(tfBal('5400'))->toBe('25.000')->and(tfBal('2100'))->toBe('125.000');

    $this->tickets->refund($t->fresh(), 'Refund processed', supplierRefund: '75', customerRefund: '95');
    expect(tfBal('2100'))->toBe('50.000')->and(tfBal('5100'))->toBe('25.000');
    expect($t->events()->whereNull('financially_posted_at')->count())->toBe(0);

    // customer side is never posted here: no receivables or income from ticket operations
    expect(tfBal('1200'))->toBe('0.000')->and(tfBal('4400'))->toBe('0.000');
});

it('posts pending events when an unposted ticket is posted later', function () {
    $t = tfTicket($this->booking, '9105555555555', '100', '130');
    $this->tickets->cancel($t, 'Changed plans', supplierCharge: '10', customerCharge: '20');
    expect(JournalEntry::count())->toBe(0);

    $this->poster->post($t->fresh());
    expect(tfBal('5100'))->toBe('100.000')->and(tfBal('5400'))->toBe('10.000')->and(tfBal('2100'))->toBe('110.000');
});

it('posts one fare per reissue chain and books reissue fees to reissue costs', function () {
    $wy = Airline::where('iata_code', 'WY')->value('id');
    $ap = fn ($c) => Airport::where('iata_code', $c)->value('id');
    $t = tfTicket($this->booking, '9106666666666', '100', '130');
    $this->poster->post($t);

    $new = $this->tickets->reissue($t->fresh(), ['ticket_number' => '9106666666667'], [tfSeg($wy, $ap, '+30 days')], 'Date change', supplierCharge: '15', customerCharge: '25');
    expect($new->fresh()->isPosted())->toBeTrue()->and($new->fresh()->journal_entry_id)->toBeNull()
        ->and(tfBal('5100'))->toBe('100.000')->and(tfBal('5410'))->toBe('15.000')->and(tfBal('2100'))->toBe('115.000');

    // Unposted chain: posting the replacement posts the original's fare once.
    $t2 = tfTicket($this->booking, '9107777777777', '50', '70');
    $n2 = $this->tickets->reissue($t2, ['ticket_number' => '9107777777778'], [tfSeg($wy, $ap, '+40 days')], 'Route change');
    expect($this->poster->post($n2))->toBe(2)->and(tfBal('5100'))->toBe('150.000');
});

it('routes invoiced tickets and charges to the right income accounts', function () {
    $t = tfTicket($this->booking, '9108888888888', '100', '130');
    $this->tickets->cancel($t, 'Cancelled', supplierCharge: '10', customerCharge: '20');
    $event = $t->events()->where('customer_charge', '>', 0)->first();

    $billing = app(BillingService::class);
    $billing->issue($billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [
        ['description' => 'Ticket', 'quantity' => 1, 'unit_price' => '130', 'source' => "ticket:{$t->id}"],
        ['description' => 'Cancellation fee', 'quantity' => 1, 'unit_price' => '20', 'source' => "ticket_event:{$event->id}"],
    ]));
    expect(tfBal('4100'))->toBe('130.000')->and(tfBal('4400'))->toBe('20.000')->and(tfBal('4900'))->toBe('0.000');
});

it('reports booking profitability including charges, refunds, invoiced and posting status', function () {
    $t = tfTicket($this->booking, '9109999999999', '100', '130');
    tfTicket($this->booking, '9109999999990', '80', '100');
    $this->tickets->cancel($t, 'Cancelled', supplierCharge: '10', customerCharge: '20');
    $this->poster->post($t->fresh());

    $billing = app(BillingService::class);
    $billing->issue($billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [
        ['description' => 'Ticket', 'quantity' => 1, 'unit_price' => '130', 'source' => "ticket:{$t->id}"],
    ]));

    $p = app(BookingProfitability::class)->forBooking($this->booking);
    expect($p)->toMatchArray(['revenue' => '250.000', 'cost' => '190.000', 'profit' => '60.000', 'margin' => '24.0',
        'invoiced' => '130.000', 'not_invoiced' => '120.000', 'tickets' => 2, 'posted' => 1]);

    $r = app(BookingProfitability::class)->report(now()->startOfMonth()->toDateString(), now()->toDateString());
    expect($r['rows'])->toHaveCount(1)->and($r['totals']['profit'])->toBe('60.000');
});

it('posts from the booking page and serves the profitability report', function () {
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);
    tfTicket($this->booking, '9100000000001');
    tfTicket($this->booking, '9100000000002');

    Livewire::test(ViewBooking::class, ['record' => $this->booking->id])->callAction('post')->assertNotified('2 ticket(s) posted');
    expect(Ticket::whereNull('financially_posted_at')->count())->toBe(0)->and(tfBal('5100'))->toBe('200.000');

    $this->get("/app/{$this->tenant->slug}/bookings/profitability")->assertOk()->assertSee($this->booking->reference);
});
