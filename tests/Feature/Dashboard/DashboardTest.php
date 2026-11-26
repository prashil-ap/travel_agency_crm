<?php

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Dashboard\AgencyDashboard;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create(['name' => 'Dash Travel']);
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin, ['name' => 'Aisha Rahman']);
    $this->actingAs($this->admin);
    postWithoutVerification($this->tenant);
    $this->customer = Customer::factory()->create();
});

afterEach(fn () => Carbon::setTestNow());

function seedActivity(): void
{
    $customer = test()->customer;
    $booking = app(BookingService::class)->create(['customer_id' => $customer->id, 'booking_date' => '2026-06-15', 'pnr' => 'DASH01']);
    $pax = app(BookingService::class)->addPassenger($booking, ['first_name' => 'Sara', 'last_name' => 'Hinai']);
    $wy = Airline::where('iata_code', 'WY')->value('id');
    $air = fn ($c) => Airport::where('iata_code', $c)->value('id');
    app(TicketService::class)->issue($booking, ['passenger_id' => $pax->id, 'airline_id' => $wy, 'ticket_number' => '9104444444444', 'issue_date' => '2026-06-15', 'purchase_cost' => '90', 'selling_price' => '110'],
        [['airline_id' => $wy, 'flight_number' => 'WY601', 'departure_airport_id' => $air('MCT'), 'arrival_airport_id' => $air('DXB'), 'departure_at' => '2026-06-18 08:00', 'arrival_at' => '2026-06-18 09:15']]);

    $billing = app(BillingService::class);
    $inv = $billing->issue($billing->createDraft(DocumentType::Invoice, ['customer_id' => $customer->id, 'issue_date' => '2026-06-01', 'due_date' => '2026-06-10'], [['description' => 'Package', 'quantity' => 1, 'unit_price' => '300']]));
    $billing->recordReceipt(['customer_id' => $customer->id, 'amount' => '100', 'method' => 'cash', 'receipt_date' => '2026-06-15'], [['document_id' => $inv->id, 'amount' => '100']]);

    $acc = fn ($c) => Account::where('code', $c)->first();
    app(PostingService::class)->post(VoucherType::Journal, '2026-06-02', 'Capital', [['account' => $acc('1110'), 'debit' => '400'], ['account' => $acc('1120'), 'debit' => '2000'], ['account' => $acc('3100'), 'credit' => '2400']]);
    app(PostingService::class)->post(VoucherType::Receipt, '2026-06-15', 'Fees', [['account' => $acc('1110'), 'debit' => '50'], ['account' => $acc('4300'), 'credit' => '50']]);
    app(PostingService::class)->post(VoucherType::Payment, '2026-06-05', 'Rent', [['account' => $acc('6100'), 'debit' => '300'], ['account' => $acc('1120'), 'credit' => '300']]);
}

it('derives every figure from real records and the ledger', function () {
    seedActivity();
    $d = app(AgencyDashboard::class)->for($this->admin);

    expect($d['operations']['bookings_today'])->toBe(1)
        ->and($d['operations']['tickets_month'])->toBe(1)
        ->and($d['operations']['ticket_sales_month'])->toBe('110.000')
        ->and($d['operations']['departures'])->toHaveCount(1)
        ->and($d['sales']['invoiced_month'])->toBe('300.000')
        ->and($d['sales']['receipts_today'])->toBe('100.000')
        ->and($d['sales']['outstanding'])->toBe('200.000')
        ->and($d['sales']['overdue'])->toBe('200.000')
        ->and($d['sales']['overdue_count'])->toBe(1)
        ->and($d['finance']['cash'])->toBe('550.000')
        ->and($d['finance']['bank'])->toBe('1700.000')
        ->and($d['finance']['today']['income'])->toBe('50.000')
        ->and($d['finance']['month'])->toBe(['income' => '350.000', 'expense' => '300.000', 'profit' => '50.000'])
        ->and(end($d['finance']['months'])['label'])->toBe('Jun');
});

it('shows honest empty states when there is no data', function () {
    $d = app(AgencyDashboard::class)->for($this->admin);
    expect($d['operations']['bookings_total'])->toBe(0)->and($d['finance']['has_postings'])->toBeFalse()->and($d['sales']['outstanding'])->toBe('0.000');

    $this->get("/app/{$this->tenant->slug}")->assertOk()
        ->assertSee('Good afternoon, Aisha') // 09:00 UTC = 13:00 in the agency's timezone (Asia/Muscat)
        ->assertSee('No accounting entries yet')
        ->assertSee('No departures in the next 7 days');
});

it('renders the full dashboard for an organisation admin with quick actions', function () {
    seedActivity();

    $this->get("/app/{$this->tenant->slug}")->assertOk()
        ->assertSeeInOrder(['Travel operations', 'Sales &amp; receivables', 'Finance'], false)
        ->assertSee('New booking')->assertSee('New invoice')->assertSee('Record receipt')
        ->assertSee('DASH01')->assertSee('OMR 550.000')->assertSee('Recent activity');
});

it('gives accountants a finance-first dashboard', function () {
    seedActivity();
    $accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    actingInTenant($this->tenant);

    expect(app(AgencyDashboard::class)->for($accountant)['focus'])->toBe('finance');
    $this->actingAs($accountant)->get("/app/{$this->tenant->slug}")->assertOk()
        ->assertSeeInOrder(['Finance', 'Sales &amp; receivables', 'Travel operations'], false)
        ->assertDontSee('New booking');
});

it('hides finance and activity from booking staff', function () {
    seedActivity();
    $staff = staffWithRole($this->tenant, SystemRole::BookingStaff);
    actingInTenant($this->tenant);
    $d = app(AgencyDashboard::class)->for($staff);

    expect($d['focus'])->toBe('operations')->and($d['finance'])->toBeNull()->and($d['activity'])->toBeNull()
        ->and(collect($d['actions'])->pluck('label')->all())->not->toContain('Record receipt', 'Cash & bank entry');

    $this->actingAs($staff)->get("/app/{$this->tenant->slug}")->assertOk()
        ->assertDontSee('Cash balance')->assertDontSee('Recent activity')->assertSee('Upcoming departures');
});

it('hides finance when the Accounting module is off', function () {
    actingInTenant($this->tenant);
    app(\App\Domain\Modules\ModuleAccess::class)->disable($this->tenant, Module::Credit);
    app(\App\Domain\Modules\ModuleAccess::class)->disable($this->tenant, Module::AdvancedReports);
    app(\App\Domain\Modules\ModuleAccess::class)->disable($this->tenant, Module::Accounting);

    expect(app(AgencyDashboard::class)->for($this->admin)['finance'])->toBeNull();
});

it('renders the platform dashboard per platform role', function () {
    actingInTenant($this->tenant);
    app(\App\Domain\Tenancy\TenantContext::class)->forget();

    $this->actingAs(platformUser())->get('/platform')->assertOk()
        ->assertSee('Platform overview')->assertSee('Monthly recurring revenue')->assertSee('New tenant');
    $this->actingAs(platformUser(PlatformRole::SupportAdmin))->get('/platform')->assertOk()
        ->assertSee('Platform overview')->assertDontSee('New tenant');
});
