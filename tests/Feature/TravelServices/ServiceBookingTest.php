<?php

use App\Domain\Flights\Services\BookingService;
use App\Domain\MasterData\Services\ExchangeRateService;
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
use App\Domain\TravelServices\Exceptions\ServiceRuleViolation;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Models\ServiceBookingEvent;
use App\Domain\TravelServices\Services\ServiceBookingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

function servicesTenant(?array $modules = null): Tenant
{
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules($modules ?? Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($tenant);

    return $tenant->refresh();
}

/** Minimal valid input per module. */
function serviceInput(Module $module): array
{
    return match ($module) {
        Module::Hotels => [['service_date' => '2027-01-10', 'end_date' => '2027-01-13'], ['hotel_name' => 'Al Bustan Palace', 'city' => 'Muscat', 'country' => 'om', 'rooms' => 1, 'adults' => 2, 'board_basis' => 'BB']],
        Module::Visas => [['service_date' => '2027-01-05'], ['applicant_name' => 'Ravi Kumar', 'applicant_nationality' => 'IN', 'destination_country' => 'ae', 'visa_type' => 'Tourist 30 days', 'entry_type' => 'single', 'application_date' => '2027-01-05', 'passport_number' => 'z1234567']],
        Module::Tours => [['service_date' => '2027-02-01', 'end_date' => '2027-02-01'], ['package_name' => 'Wahiba Sands day trip', 'destination' => 'Wahiba Sands', 'adults' => 4]],
        Module::Holidays => [['service_date' => '2027-03-01', 'end_date' => '2027-03-07'], ['package_name' => 'Georgia 7 nights', 'destination' => 'Tbilisi', 'country' => 'GE', 'adults' => 2, 'children' => 1]],
        Module::Insurance => [['service_date' => '2027-03-01', 'end_date' => '2027-03-07'], ['plan_name' => 'Schengen basic', 'coverage_area' => 'Europe', 'insured_count' => 2]],
        Module::Transport => [['service_date' => '2027-01-10'], ['pickup_location' => 'MCT Airport', 'dropoff_location' => 'Al Bustan Palace', 'pickup_at' => '2027-01-10 09:30', 'passengers' => 2, 'vehicle_type' => 'Sedan']],
    };
}

beforeEach(function () {
    $this->tenant = servicesTenant();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    $this->actingAs($this->admin);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
    $this->svc = app(ServiceBookingService::class);
});

function makeService(Module $module, array $coreOverrides = [], array $detailOverrides = []): ServiceBooking
{
    [$core, $detail] = serviceInput($module);

    return app(ServiceBookingService::class)->create(
        $module,
        ['customer_id' => test()->customer->id, 'purchase_cost' => '80', 'selling_price' => '100', ...$core, ...$coreOverrides],
        [...$detail, ...$detailOverrides],
    );
}

it('creates a booking for every module with its own reference series and detail record', function (Module $module, string $prefix) {
    $s = makeService($module);

    expect($s->reference)->toBe("{$prefix}00001")
        ->and($s->module)->toBe($module)
        ->and($s->status)->toBe(ServiceStatus::Pending)
        ->and($s->profit_base)->toBe('20.000')
        ->and($s->fresh()->detail())->not->toBeNull()
        ->and(ServiceBookingEvent::where('type', 'created')->count())->toBe(1);
})->with([
    [Module::Hotels, 'HTL-'], [Module::Visas, 'VIS-'], [Module::Tours, 'TUR-'],
    [Module::Holidays, 'HOL-'], [Module::Insurance, 'INS-'], [Module::Transport, 'TRF-'],
]);

it('validates module-specific details and dates', function () {
    expect(fn () => makeService(Module::Hotels, ['end_date' => '2027-01-10']))->toThrow(ServiceRuleViolation::class, 'Check-out must be after check-in');
    expect(fn () => makeService(Module::Hotels, detailOverrides: ['hotel_name' => '']))->toThrow(ServiceRuleViolation::class, 'hotel name');
    expect(fn () => makeService(Module::Hotels, detailOverrides: ['board_basis' => 'XX']))->toThrow(ServiceRuleViolation::class);
    expect(fn () => makeService(Module::Holidays, ['end_date' => '2027-02-01']))->toThrow(ServiceRuleViolation::class, 'Return date');
    expect(fn () => makeService(Module::Insurance, ['end_date' => null]))->toThrow(ServiceRuleViolation::class, 'end date is required');
    expect(fn () => makeService(Module::Transport, detailOverrides: ['dropoff_location' => 'MCT Airport']))->toThrow(ServiceRuleViolation::class);
    expect(fn () => makeService(Module::Visas, detailOverrides: ['valid_from' => '2027-02-01', 'valid_until' => '2027-01-01']))->toThrow(ServiceRuleViolation::class);
});

it('stores visa passports encrypted and normalises codes', function () {
    $s = makeService(Module::Visas);
    $visa = $s->fresh()->visaApplication;

    expect($visa->passport_number)->toBe('Z1234567')->and($visa->destination_country)->toBe('AE')
        ->and(DB::table('visa_applications')->value('passport_number'))->not->toContain('Z1234567');
});

it('converts foreign currency with the rate on the booking date', function () {
    app(ExchangeRateService::class)->setRate('EUR', '0.42', now()->subDay());
    $s = makeService(Module::Holidays, ['currency' => 'EUR', 'purchase_cost' => '1000', 'selling_price' => '1200']);

    expect($s->purchase_cost_base)->toBe('420.000')->and($s->selling_price_base)->toBe('504.000')->and($s->profit_base)->toBe('84.000');
});

it('moves through status, cancels with charges and refunds with profitability', function () {
    $s = makeService(Module::Hotels);
    $s = $this->svc->changeStatus($s, ServiceStatus::Confirmed);
    expect(fn () => $this->svc->changeStatus($s, ServiceStatus::Cancelled))->toThrow(ServiceRuleViolation::class);

    // Sold 100, cost 80. Cancel: hotel keeps 30, we charge customer 40. Refund: hotel returns 50, we return 60.
    $this->svc->cancel($s, 'Guest cancelled', supplierCharge: '30', customerCharge: '40');
    $this->svc->refund($s->fresh(), 'Refund', supplierRefund: '50', customerRefund: '60');

    // revenue 100+40-60 = 80 ; cost 80+30-50 = 60 ; profit 20
    expect($s->fresh()->status)->toBe(ServiceStatus::Refunded)
        ->and($this->svc->profitability($s->fresh()))->toMatchArray(['revenue' => '80.000', 'cost' => '60.000', 'profit' => '20.000']);

    expect(fn () => $this->svc->cancel($s->fresh(), 'again'))->toThrow(ServiceRuleViolation::class);
    expect(fn () => $this->svc->update($s->fresh(), ['notes' => 'x']))->toThrow(ServiceRuleViolation::class);
});

it('caps refunds and requires a reason', function () {
    $s = makeService(Module::Tours);
    expect(fn () => $this->svc->refund($s, 'x', customerRefund: '101'))->toThrow(ServiceRuleViolation::class, 'selling price');
    expect(fn () => $this->svc->refund($s, 'x', supplierRefund: '81'))->toThrow(ServiceRuleViolation::class, 'purchase cost');
    expect(fn () => $this->svc->cancel($s, '  '))->toThrow(ServiceRuleViolation::class, 'reason');
});

it('edits amounts and details with before/after history, and locks them once posted', function () {
    $s = makeService(Module::Hotels);
    $this->svc->update($s, ['selling_price' => '110', 'end_date' => '2027-01-14'], ['room_type' => 'Deluxe sea view']);

    $s = $s->fresh();
    $e = ServiceBookingEvent::where('type', 'updated')->first();
    expect($s->profit_base)->toBe('30.000')->and($s->hotelStay->room_type)->toBe('Deluxe sea view')
        ->and($e->details['changed'])->toContain('selling_price', 'end_date')
        ->and($e->details['detail_changed'])->toBe(['room_type']);

    $s->forceFill(['financially_posted_at' => now()])->save();
    expect(fn () => $this->svc->update($s->fresh(), ['selling_price' => '1']))->toThrow(ServiceRuleViolation::class, 'posted');
    $this->svc->update($s->fresh(), ['notes' => 'Late check-in requested']); // non-financial edits still allowed
});

it('runs the visa processing workflow', function () {
    $s = makeService(Module::Visas);

    expect(fn () => $this->svc->updateVisaStatus($s, VisaStatus::Approved))->toThrow(ServiceRuleViolation::class);
    $this->svc->updateVisaStatus($s, VisaStatus::Submitted, ['government_reference' => 'GDRFA-778899']);
    expect(fn () => $this->svc->updateVisaStatus($s, VisaStatus::Approved))->toThrow(ServiceRuleViolation::class, 'validity');
    $this->svc->updateVisaStatus($s, VisaStatus::Approved, ['valid_from' => '2027-01-08', 'valid_until' => '2027-02-07']);

    $visa = $s->fresh()->visaApplication;
    expect($visa->application_status)->toBe(VisaStatus::Approved)
        ->and($visa->government_reference)->toBe('GDRFA-778899')
        ->and($visa->valid_until->toDateString())->toBe('2027-02-07');

    expect(fn () => $this->svc->updateVisaStatus(makeService(Module::Hotels), VisaStatus::Submitted))->toThrow(ServiceRuleViolation::class);
});

it('adds guests from the customer travellers only, and links flight bookings of the same customer', function () {
    $s = makeService(Module::Hotels);
    $t = $this->customer->travellers()->create(['first_name' => 'Maryam', 'last_name' => 'Rashdi']);
    expect($this->svc->addGuest($s, ['traveller_id' => $t->id])->full_name)->toBe('Maryam Rashdi');

    $foreign = Customer::factory()->create()->travellers()->create(['first_name' => 'X', 'last_name' => 'Y']);
    expect(fn () => $this->svc->addGuest($s, ['traveller_id' => $foreign->id]))->toThrow(ServiceRuleViolation::class);

    $flight = app(BookingService::class)->create(['customer_id' => $this->customer->id]);
    expect(makeService(Module::Transport, ['booking_id' => $flight->id])->booking_id)->toBe($flight->id);
    $otherFlight = app(BookingService::class)->create(['customer_id' => Customer::factory()->create()->id]);
    expect(fn () => makeService(Module::Transport, ['booking_id' => $otherFlight->id]))->toThrow(ServiceRuleViolation::class, 'same customer');
});

it('deletes only pending services', function () {
    $pending = makeService(Module::Tours);
    $this->svc->delete($pending);
    expect(ServiceBooking::find($pending->id))->toBeNull();

    $confirmed = $this->svc->changeStatus(makeService(Module::Tours), ServiceStatus::Confirmed);
    expect(fn () => $this->svc->delete($confirmed))->toThrow(ServiceRuleViolation::class);
});

it('enforces per-module permissions and module entitlement', function () {
    $staff = staffWithRole($this->tenant, SystemRole::BookingStaff);
    $this->actingAs($staff);
    actingInTenant($this->tenant);

    $s = makeService(Module::Hotels);
    $this->svc->cancel($s, 'Booking staff may cancel');
    expect(fn () => $this->svc->refund($s->fresh(), 'x'))->toThrow(AuthorizationException::class);

    $this->actingAs($this->admin);
    app(ModuleAccess::class)->disable($this->tenant, Module::Visas);
    expect(fn () => makeService(Module::Visas))->toThrow(AuthorizationException::class);
});

it('isolates service bookings between tenants', function () {
    $s = makeService(Module::Hotels);
    actingInTenant(servicesTenant());

    expect(ServiceBooking::find($s->id))->toBeNull();
});
