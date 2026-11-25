<?php

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Enums\VisaStatus;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Services\ServiceBookingService;
use App\Filament\App\Resources\Hotels\Pages\CreateHotel;
use App\Filament\App\Resources\Hotels\Pages\EditHotel;
use App\Filament\App\Resources\Hotels\Pages\ViewHotel;
use App\Filament\App\Resources\Visas\Pages\ViewVisa;
use Filament\Facades\Filament;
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
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
});

it('opens every module list and create page', function (string $slug) {
    $this->get("/app/{$this->tenant->slug}/{$slug}")->assertOk();
    $this->get("/app/{$this->tenant->slug}/{$slug}/create")->assertOk();
})->with(['hotels', 'visas', 'tours', 'holidays', 'insurance', 'transfers']);

it('creates a hotel booking from the form and edits it', function () {
    Livewire::test(CreateHotel::class)
        ->fillForm([
            'customer_id' => $this->customer->id, 'service_date' => '2027-01-10', 'end_date' => '2027-01-12',
            'currency' => 'OMR', 'purchase_cost' => '90', 'selling_price' => '110',
            'detail' => ['hotel_name' => 'Shangri-La Barr Al Jissah', 'city' => 'Muscat', 'rooms' => 1, 'adults' => 2, 'children' => 0, 'board_basis' => 'HB'],
        ])
        ->call('create')->assertHasNoFormErrors();

    $s = ServiceBooking::firstOrFail();
    expect($s->reference)->toBe('HTL-00001')->and($s->hotelStay->board_basis)->toBe('HB');

    Livewire::test(EditHotel::class, ['record' => $s->id])
        ->assertSchemaStateSet(['detail.hotel_name' => 'Shangri-La Barr Al Jissah'])
        ->fillForm(['detail.room_type' => 'Ocean view', 'selling_price' => '120'])
        ->call('save')->assertHasNoFormErrors();

    expect($s->fresh()->hotelStay->room_type)->toBe('Ocean view')->and($s->fresh()->profit_base)->toBe('30.000');

    $this->get("/app/{$this->tenant->slug}/hotels/{$s->id}")->assertOk()->assertSee('Shangri-La')->assertSee('2 nights');
});

it('shows a friendly message for invalid dates instead of failing', function () {
    Livewire::test(CreateHotel::class)
        ->fillForm([
            'customer_id' => $this->customer->id, 'service_date' => '2027-01-10', 'end_date' => '2027-01-10',
            'currency' => 'OMR', 'purchase_cost' => '90', 'selling_price' => '110',
            'detail' => ['hotel_name' => 'X', 'city' => 'Muscat', 'rooms' => 1, 'adults' => 1],
        ])
        ->call('create')
        ->assertNotified('Cannot create booking');

    expect(ServiceBooking::count())->toBe(0);
});

it('confirms, cancels and refunds from the view page', function () {
    $s = app(ServiceBookingService::class)->create(Module::Hotels,
        ['customer_id' => $this->customer->id, 'service_date' => '2027-01-10', 'end_date' => '2027-01-12', 'purchase_cost' => '80', 'selling_price' => '100'],
        ['hotel_name' => 'H', 'city' => 'Muscat', 'rooms' => 1, 'adults' => 1]);

    Livewire::test(ViewHotel::class, ['record' => $s->id])->callAction('confirm');
    expect($s->fresh()->status)->toBe(ServiceStatus::Confirmed);

    Livewire::test(ViewHotel::class, ['record' => $s->id])
        ->callAction('cancel', data: ['reason' => 'Guest cancelled', 'supplier_charge' => '20', 'customer_charge' => '25']);
    Livewire::test(ViewHotel::class, ['record' => $s->id])
        ->callAction('refund', data: ['reason' => 'Refund', 'supplier_refund' => '60', 'customer_refund' => '75']);

    expect($s->fresh()->status)->toBe(ServiceStatus::Refunded)
        ->and(app(ServiceBookingService::class)->profitability($s->fresh())['profit'])->toBe('10.000');
});

it('updates visa status from the view page', function () {
    $s = app(ServiceBookingService::class)->create(Module::Visas,
        ['customer_id' => $this->customer->id, 'service_date' => '2027-01-05', 'purchase_cost' => '20', 'selling_price' => '30'],
        ['applicant_name' => 'Ravi Kumar', 'destination_country' => 'AE', 'visa_type' => 'Tourist', 'entry_type' => 'single', 'application_date' => '2027-01-05']);

    Livewire::test(ViewVisa::class, ['record' => $s->id])
        ->callAction('visaStatus', data: ['status' => 'submitted', 'government_reference' => 'APP-123']);

    expect($s->fresh()->visaApplication->application_status)->toBe(VisaStatus::Submitted);
    $this->get("/app/{$this->tenant->slug}/visas")->assertOk()->assertSee('Ravi Kumar');
});

it('keeps each module screen to its own records', function () {
    $svc = app(ServiceBookingService::class);
    $hotel = $svc->create(Module::Hotels, ['customer_id' => $this->customer->id, 'service_date' => '2027-01-10', 'end_date' => '2027-01-11', 'purchase_cost' => '1', 'selling_price' => '1'], ['hotel_name' => 'Only Hotel', 'city' => 'X', 'rooms' => 1, 'adults' => 1]);

    $this->get("/app/{$this->tenant->slug}/tours")->assertOk()->assertDontSee('HTL-00001');
    $this->get("/app/{$this->tenant->slug}/tours/{$hotel->id}")->assertNotFound();
});

it('hides and blocks a module when it is switched off, keeping its data', function () {
    $svc = app(ServiceBookingService::class);
    $s = $svc->create(Module::Insurance, ['customer_id' => $this->customer->id, 'service_date' => '2027-01-10', 'end_date' => '2027-01-20', 'purchase_cost' => '5', 'selling_price' => '9'], ['plan_name' => 'Basic', 'insured_count' => 1]);

    app(ModuleAccess::class)->disable($this->tenant, Module::Insurance);
    $this->get("/app/{$this->tenant->slug}/insurance")->assertForbidden();
    $this->get("/app/{$this->tenant->slug}/insurance/{$s->id}")->assertForbidden();
    actingInTenant($this->tenant); // each request clears the context when it ends
    expect(ServiceBooking::find($s->id))->not->toBeNull();

    app(ModuleAccess::class)->enable($this->tenant, Module::Insurance);
    $this->get("/app/{$this->tenant->slug}/insurance/{$s->id}")->assertOk();
});

it('denies module screens to roles without permission', function () {
    $this->actingAs(staffWithRole($this->tenant, SystemRole::Cashier))
        ->get("/app/{$this->tenant->slug}/hotels")->assertForbidden();
    $this->actingAs(staffWithRole($this->tenant, SystemRole::Auditor))
        ->get("/app/{$this->tenant->slug}/hotels")->assertOk();
    $this->actingAs(staffWithRole($this->tenant, SystemRole::Auditor))
        ->get("/app/{$this->tenant->slug}/hotels/create")->assertForbidden();
});
