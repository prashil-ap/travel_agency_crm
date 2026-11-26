<?php

namespace Database\Seeders;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Accounting\Services\JournalVoucherService;
use App\Domain\Accounting\Services\PostingGateway;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\BillingSettings;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Expenses\Models\RecurringExpense;
use App\Domain\Expenses\Services\ExpenseService;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Flights\Services\TicketPostingService;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Modules\Module;
use App\Domain\Notifications\FinancialAlerts;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Parties\Services\CreditProfileService;
use App\Domain\Payables\Services\PayablesService;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Platform\Services\TenantAdministration;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\StaffService;
use App\Domain\Staff\SystemRole;
use App\Domain\Staff\TenantPermissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Enums\VisaStatus;
use App\Domain\TravelServices\Services\ServiceBookingService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * DEMO AGENCY — "Muscat Horizon Travel & Tours" (slug: muscat-horizon, Business plan, all modules).
 *
 *   php artisan db:seed --class=DemoAgencySeeder
 *
 * Creates one user per role and a realistic month of activity through the application's own
 * services (permissions, numbering, posting rules, verification and audit all apply), acting as the
 * user each step belongs to. Idempotent: does nothing if the demo agency already exists.
 *
 * Password for every demo user: DEMO_PASSWORD from .env (default "Demo@12345").
 * Refuses to run in production unless DEMO_SEED_ALLOWED=true is set (for a dedicated demo server).
 * See docs/DEMO-GUIDE.md.
 */
class DemoAgencySeeder extends Seeder
{
    public const SLUG = 'muscat-horizon';

    public const USERS = [
        'admin' => ['admin@horizon.demo', 'Khalid Al Harthy', SystemRole::OrganisationAdmin],
        'manager' => ['manager@horizon.demo', 'Aisha Al Balushi', SystemRole::Manager],
        'booking' => ['booking@horizon.demo', 'Salim Al Rawahi', SystemRole::BookingStaff],
        'accountant' => ['accountant@horizon.demo', 'Fatma Al Lawati', SystemRole::Accountant],
        'cashier' => ['cashier@horizon.demo', 'Rashid Al Amri', SystemRole::Cashier],
        'auditor' => ['auditor@horizon.demo', 'Maryam Al Kindi', SystemRole::Auditor],
    ];

    /** @var array<string, User> */
    private array $u = [];

    private Tenant $tenant;

    private CarbonImmutable $today;

    public function run(): void
    {
        if (app()->isProduction() && ! filter_var(env('DEMO_SEED_ALLOWED', false), FILTER_VALIDATE_BOOL)) {
            $this->command?->warn('Demo data is not seeded in production. Set DEMO_SEED_ALLOWED=true on a dedicated demo server.');

            return;
        }
        if (Tenant::where('slug', self::SLUG)->exists()) {
            $this->command?->info('Demo agency already exists — nothing to do. (Delete it from the platform panel to re-seed.)');

            return;
        }
        $this->call([ReferenceDataSeeder::class, PlanSeeder::class]);
        $this->today = CarbonImmutable::today();
        $password = (string) env('DEMO_PASSWORD', 'Demo@12345');

        // All-or-nothing: a failure part-way leaves no half-built demo agency behind.
        \Illuminate\Support\Facades\DB::transaction(fn () => $this->seedAgency($password));

        // Alerts are sent after commit by design; re-send the verification ones inside the tenant
        // (the after-commit callbacks ran outside it). Deduplicated, so this is safe.
        app(TenantContext::class)->run($this->tenant, function () {
            foreach (PostingRequest::where('status', 'pending')->get() as $request) {
                app(FinancialAlerts::class)->pendingVerification($request);
            }
        });

        $this->command?->info('Demo agency "Muscat Horizon Travel & Tours" seeded. Logins: docs/DEMO-GUIDE.md');
    }

    private function seedAgency(string $password): void
    {

        // ------------------------------------------------------------------ agency + team
        $this->tenant = app(TenantAdministration::class)->onboard([
            'name' => 'Muscat Horizon Travel & Tours', 'slug' => self::SLUG, 'legal_name' => 'Muscat Horizon Travel & Tours LLC',
            'timezone' => 'Asia/Muscat', 'base_currency' => 'OMR', 'default_locale' => 'en', 'country_code' => 'OM',
        ], Plan::where('code', 'business')->firstOrFail(), ['name' => self::USERS['admin'][1], 'email' => self::USERS['admin'][0], 'password' => $password]);
        app(SubscriptionService::class)->activate($this->tenant, Plan::where('code', 'business')->firstOrFail(), BillingInterval::Annual);
        $this->tenant->refresh();
        $this->u['admin'] = User::where('email', self::USERS['admin'][0])->firstOrFail();

        $this->in('admin', function () use ($password) {
            foreach (self::USERS as $key => [$email, $name, $role]) {
                if ($key === 'admin') {
                    continue;
                }
                $roleId = app(RoleProvisioner::class)->role($this->tenant, $role)->id;
                $this->u[$key] = app(StaffService::class)->addStaff($this->u['admin'], $name, $email, $password, [$roleId]);
            }
            app(BillingSettings::class)->update([
                'vat_number' => 'OM1100123456', 'cr_number' => '1234567', 'address' => 'Al Khuwair, Way 3021, Muscat, Sultanate of Oman',
                'phone' => '+968 2449 0000', 'email' => 'accounts@horizon.demo', 'default_due_days' => 7,
                'invoice_footer' => 'Thank you for travelling with Muscat Horizon. Bank: Bank Muscat · IBAN OM00 0000 0000 0000 0000 000',
            ]);
            $fx = app(ExchangeRateService::class);
            foreach (['USD' => '0.38500000', 'AED' => '0.10480000', 'EUR' => '0.41800000', 'INR' => '0.00461000', 'SAR' => '0.10260000'] as $cur => $rate) {
                $fx->setRate($cur, $rate, $this->today->subDays(60), 'Demo rate');
            }
        });

        // ------------------------------------------------------------------ contacts
        $s = [];
        $c = [];
        $this->in('admin', function () use (&$s, &$c) {
            foreach ([
                'airline' => ['Oman Air Sales (BSP)', 'airline', 'Hilal Al Siyabi', 15, '5000'],
                'consolidator' => ['Gulf Ticket Consolidators LLC', 'consolidator', 'Nasser Al Hinai', 30, '8000'],
                'hotel' => ['Arabian Bed Bank', 'hotel', 'Priya Nair', 30, '6000'],
                'visa' => ['Emirates Visa Services', 'visa', 'Omar Haddad', 7, null],
                'tour' => ['Salalah Discovery Tours', 'tour_operator', 'Said Al Mashani', 15, null],
                'insurance' => ['Dhofar Insurance Co.', 'insurance', 'Lina Saleh', 30, null],
                'transport' => ['Al Mouj Limousine', 'transport', 'Yousuf Al Busaidi', 7, null],
            ] as $key => [$name, $type, $contact, $terms, $limit]) {
                $s[$key] = Supplier::create([
                    'name' => $name, 'type' => $type, 'contact_person' => $contact, 'phone' => '+968 9'.random_int(1000000, 9999999),
                    'email' => str($name)->slug().'@supplier.demo', 'city' => 'Muscat', 'country' => 'OM', 'currency' => 'OMR',
                    'payment_terms_days' => $terms, 'credit_enabled' => $limit !== null, 'credit_limit' => $limit ?? '0', 'status' => 'active',
                ]);
            }
            foreach ([
                'ahmed' => ['individual', 'Ahmed Al Farsi', 'OM'], 'sara' => ['individual', 'Sara Al Hashmi', 'OM'],
                'john' => ['individual', 'John Matthews', 'GB'], 'priya' => ['individual', 'Priya Menon', 'IN'],
                'oq' => ['corporate', 'OQ Energy Services', 'OM'], 'bank' => ['corporate', 'National Finance Bank SAOG', 'OM'],
                'school' => ['corporate', 'Muscat International School', 'OM'],
            ] as $key => [$type, $name, $nat]) {
                $c[$key] = Customer::create([
                    'type' => $type, 'name' => $name, 'legal_name' => $type === 'corporate' ? $name : null,
                    'phone' => '+968 9'.random_int(1000000, 9999999), 'email' => str($name)->slug().'@customer.demo',
                    'nationality' => $nat, 'city' => 'Muscat', 'country' => 'OM', 'currency' => 'OMR', 'status' => 'active',
                ]);
                if ($type === 'individual') {
                    [$first, $last] = explode(' ', $name, 2);
                    $c[$key]->travellers()->create(['first_name' => $first, 'last_name' => $last, 'nationality' => $nat,
                        'passport_number' => strtoupper(substr($nat, 0, 1)).random_int(1000000, 9999999), 'passport_expiry' => $this->today->addYears(4)->toDateString()]);
                } else {
                    $c[$key]->contacts()->create(['name' => 'Travel Desk', 'position' => 'Travel coordinator', 'email' => 'travel@'.str($name)->slug().'.demo', 'is_primary' => true]);
                    foreach (['Hamad Al Rashdi', 'Noor Al Zadjali', 'Imran Qureshi'] as $traveller) {
                        [$first, $last] = explode(' ', $traveller, 2);
                        $c[$key]->travellers()->create(['first_name' => $first, 'last_name' => $last, 'nationality' => 'OM']);
                    }
                }
            }
        });

        // Credit terms (accountant): two corporate credit accounts, one on hold.
        $this->in('accountant', function () use ($c) {
            $credit = app(CreditProfileService::class);
            $credit->updateTerms($c['oq'], ['credit_enabled' => true, 'credit_limit' => '2500', 'payment_terms_days' => 30]);
            $credit->updateTerms($c['bank'], ['credit_enabled' => true, 'credit_limit' => '1200', 'payment_terms_days' => 15]);
            $credit->updateTerms($c['school'], ['credit_enabled' => true, 'credit_limit' => '800', 'payment_terms_days' => 30]);
            $credit->hold($c['school'], CreditStatus::OnHold, 'Two invoices more than 30 days overdue — awaiting finance confirmation.');
        });

        // ------------------------------------------------------------------ opening capital (journal → verification)
        $this->in('accountant', function () {
            app(JournalVoucherService::class)->postManual($this->today->subDays(40)->toDateString(), 'Owner capital introduced', [
                ['account_id' => $this->acct('1120'), 'debit' => '15000'], ['account_id' => $this->acct('1110'), 'debit' => '1000'],
                ['account_id' => $this->acct('3100'), 'credit' => '16000'],
            ]);
        });
        $this->approveAllPending();

        // ------------------------------------------------------------------ flight bookings (booking staff)
        $tickets = [];
        $this->in('booking', function () use ($c, $s, &$tickets) {
            $b = app(BookingService::class);
            $t = app(TicketService::class);
            $wy = Airline::where('iata_code', 'WY')->value('id');
            $ek = Airline::where('iata_code', 'EK')->value('id') ?? $wy;
            $ap = fn ($code) => Airport::where('iata_code', $code)->value('id');
            $seg = fn ($air, $no, $from, $to, $day, $h, $mins) => ['airline_id' => $air, 'flight_number' => $no, 'departure_airport_id' => $ap($from), 'arrival_airport_id' => $ap($to),
                'departure_at' => $this->today->addDays($day)->setTime($h, 0)->format('Y-m-d H:i'), 'arrival_at' => $this->today->addDays($day)->setTime($h, 0)->addMinutes($mins)->format('Y-m-d H:i'), 'booking_class' => 'Y'];
            $ticket = function ($booking, $pax, $air, $cost, $sell, $segments, $issueDaysAgo, $cur = 'OMR') use ($t) {
                return $t->issue($booking, ['passenger_id' => $pax->id, 'airline_id' => $air, 'ticket_number' => '910'.random_int(1000000000, 9999999999),
                    'issue_date' => $this->today->subDays($issueDaysAgo)->toDateString(), 'currency' => $cur, 'purchase_cost' => $cost, 'selling_price' => $sell,
                    'travel_class' => 'economy', 'baggage_allowance' => '30 kg'], $segments);
            };

            // 1. Family trip to Dubai (2 passengers), will be invoiced and paid.
            $bk = $b->create(['customer_id' => $c['ahmed']->id, 'supplier_id' => $s['airline']->id, 'pnr' => 'HZN1A2', 'booking_date' => $this->today->subDays(20)->toDateString(), 'trip_type' => 'return']);
            $p1 = $b->addPassenger($bk, ['traveller_id' => $c['ahmed']->travellers()->value('id')]);
            $p2 = $b->addPassenger($bk, ['first_name' => 'Mariam', 'last_name' => 'Al Farsi', 'title' => 'Mrs', 'passenger_type' => 'adult']);
            $tickets['ahmed1'] = $ticket($bk, $p1, $wy, '96.000', '118.000', [$seg($wy, 'WY601', 'MCT', 'DXB', 12, 8, 75), $seg($wy, 'WY606', 'DXB', 'MCT', 19, 20, 70)], 20);
            $tickets['ahmed2'] = $ticket($bk, $p2, $wy, '96.000', '118.000', [$seg($wy, 'WY601', 'MCT', 'DXB', 12, 8, 75), $seg($wy, 'WY606', 'DXB', 'MCT', 19, 20, 70)], 20);

            // 2. Corporate trip to London (credit customer), departure in 5 days.
            $bk = $b->create(['customer_id' => $c['oq']->id, 'supplier_id' => $s['consolidator']->id, 'pnr' => 'HZN3C4', 'booking_date' => $this->today->subDays(10)->toDateString(), 'trip_type' => 'return']);
            $p = $b->addPassenger($bk, ['traveller_id' => $c['oq']->travellers()->value('id')]);
            $tickets['oq'] = $ticket($bk, $p, $wy, '420.000', '485.000', [$seg($wy, 'WY101', 'MCT', 'LHR', 5, 2, 470), $seg($wy, 'WY102', 'LHR', 'MCT', 15, 21, 450)], 10);

            // 3. Cancelled ticket with supplier penalty and customer fee.
            $bk = $b->create(['customer_id' => $c['john']->id, 'supplier_id' => $s['airline']->id, 'pnr' => 'HZN5E6', 'booking_date' => $this->today->subDays(25)->toDateString(), 'trip_type' => 'one_way']);
            $p = $b->addPassenger($bk, ['traveller_id' => $c['john']->travellers()->value('id')]);
            $tickets['john'] = $ticket($bk, $p, $ek, '180.000', '210.000', [$seg($ek, 'EK863', 'MCT', 'DXB', 30, 10, 70)], 25);

            // 4. Reissued ticket (date change) with fare difference.
            $bk = $b->create(['customer_id' => $c['priya']->id, 'supplier_id' => $s['consolidator']->id, 'pnr' => 'HZN7G8', 'booking_date' => $this->today->subDays(15)->toDateString(), 'trip_type' => 'one_way']);
            $p = $b->addPassenger($bk, ['traveller_id' => $c['priya']->travellers()->value('id')]);
            $tickets['priya'] = $ticket($bk, $p, $wy, '88.000', '105.000', [$seg($wy, 'WY203', 'MCT', 'BOM', 8, 1, 200)], 15);

            // 5. Dummy ticket (visa purpose) — low cost, service fee.
            $bk = $b->create(['customer_id' => $c['sara']->id, 'supplier_id' => $s['consolidator']->id, 'type' => 'dummy_ticket', 'pnr' => 'HZN9J0', 'booking_date' => $this->today->subDays(3)->toDateString(), 'trip_type' => 'return']);
            $p = $b->addPassenger($bk, ['traveller_id' => $c['sara']->travellers()->value('id')]);
            $tickets['sara'] = $ticket($bk, $p, $wy, '3.000', '15.000', [$seg($wy, 'WY143', 'MCT', 'IST', 40, 9, 300)], 3);
        });

        // Ticket events: cancellation (booking staff) and reissue.
        $this->in('booking', function () use (&$tickets, $s) {
            $t = app(TicketService::class);
            $t->cancel($tickets['john'], 'Customer changed travel plans', supplierCharge: '25.000', customerCharge: '35.000', date: $this->today->subDays(6)->toDateString());
            $wy = Airline::where('iata_code', 'WY')->value('id');
            $ap = fn ($code) => Airport::where('iata_code', $code)->value('id');
            $tickets['priya_new'] = $t->reissue($tickets['priya'], ['ticket_number' => '910'.random_int(1000000000, 9999999999)], [[
                'airline_id' => $wy, 'flight_number' => 'WY203', 'departure_airport_id' => $ap('MCT'), 'arrival_airport_id' => $ap('BOM'),
                'departure_at' => $this->today->addDays(14)->setTime(1, 0)->format('Y-m-d H:i'), 'arrival_at' => $this->today->addDays(14)->setTime(4, 20)->format('Y-m-d H:i'), 'booking_class' => 'Y',
            ]], 'Passenger requested a later date', supplierCharge: '15.000', customerCharge: '20.000');
        });

        // Accountant posts ticket costs to the supplier ledger (verification step for tickets).
        $this->in('accountant', function () {
            foreach (Booking::all() as $booking) {
                app(TicketPostingService::class)->postBooking($booking);
            }
        });

        // ------------------------------------------------------------------ services (booking staff)
        $this->in('booking', function () use ($c, $s) {
            $svc = app(ServiceBookingService::class);
            $hotel = $svc->create(Module::Hotels, ['customer_id' => $c['ahmed']->id, 'supplier_id' => $s['hotel']->id, 'service_date' => $this->today->addDays(12)->toDateString(),
                'end_date' => $this->today->addDays(19)->toDateString(), 'currency' => 'OMR', 'purchase_cost' => '315.000', 'selling_price' => '378.000', 'supplier_reference' => 'ABB-77821'],
                ['hotel_name' => 'Rove Downtown', 'city' => 'Dubai', 'country' => 'AE', 'rooms' => 1, 'room_type' => 'Deluxe King', 'adults' => 2, 'board_basis' => 'BB']);
            $svc->changeStatus($hotel, ServiceStatus::Confirmed);

            $visa = $svc->create(Module::Visas, ['customer_id' => $c['priya']->id, 'supplier_id' => $s['visa']->id, 'service_date' => $this->today->subDays(4)->toDateString(),
                'currency' => 'OMR', 'purchase_cost' => '28.000', 'selling_price' => '38.000'],
                ['applicant_name' => 'Priya Menon', 'destination_country' => 'AE', 'visa_type' => 'Tourist 30 days', 'entry_type' => 'single', 'duration_days' => 30,
                    'application_date' => $this->today->subDays(4)->toDateString(), 'required_documents' => [['name' => 'Passport copy', 'received' => true], ['name' => 'Photo', 'received' => true], ['name' => 'Hotel booking', 'received' => false]]]);
            $svc->updateVisaStatus($visa, VisaStatus::Submitted);
            $svc->updateVisaStatus($visa, VisaStatus::InProcess, ['government_reference' => 'UAE-IMM-2026-55120']);

            $svc->create(Module::Tours, ['customer_id' => $c['bank']->id, 'supplier_id' => $s['tour']->id, 'service_date' => $this->today->addDays(25)->toDateString(),
                'end_date' => $this->today->addDays(27)->toDateString(), 'currency' => 'OMR', 'purchase_cost' => '540.000', 'selling_price' => '660.000'],
                ['package_name' => 'Salalah Khareef Team Retreat (3 days)', 'destination' => 'Salalah', 'country' => 'OM', 'adults' => 12, 'children' => 0]);

            $svc->create(Module::Holidays, ['customer_id' => $c['sara']->id, 'supplier_id' => $s['tour']->id, 'service_date' => $this->today->addDays(40)->toDateString(),
                'end_date' => $this->today->addDays(47)->toDateString(), 'currency' => 'OMR', 'purchase_cost' => '890.000', 'selling_price' => '1050.000'],
                ['package_name' => 'Istanbul & Cappadocia 7 nights', 'destination' => 'Istanbul', 'country' => 'TR', 'adults' => 2, 'children' => 1]);

            $svc->create(Module::Insurance, ['customer_id' => $c['john']->id, 'supplier_id' => $s['insurance']->id, 'service_date' => $this->today->addDays(2)->toDateString(),
                'end_date' => $this->today->addDays(32)->toDateString(), 'currency' => 'OMR', 'purchase_cost' => '9.500', 'selling_price' => '14.000'],
                ['plan_name' => 'Travel Shield Worldwide', 'coverage_area' => 'Worldwide excl. USA', 'insured_count' => 1]);

            $svc->create(Module::Transport, ['customer_id' => $c['oq']->id, 'supplier_id' => $s['transport']->id, 'service_date' => $this->today->addDays(5)->toDateString(),
                'currency' => 'OMR', 'purchase_cost' => '18.000', 'selling_price' => '25.000'],
                ['pickup_location' => 'OQ Head Office, Al Mouj', 'dropoff_location' => 'Muscat International Airport', 'pickup_at' => $this->today->addDays(5)->setTime(23, 0)->format('Y-m-d H:i'),
                    'vehicle_type' => 'Sedan', 'passengers' => 1]);
        });

        // ------------------------------------------------------------------ billing (booking staff invoices, cashier receipts)
        $inv = [];
        $this->in('booking', function () use ($c, &$inv, $tickets) {
            $billing = app(BillingService::class);
            $vat = TaxRate::where('code', 'VAT5')->value('id');
            $zero = TaxRate::where('code', 'ZERO')->value('id');
            $cat = fn ($code) => ServiceCategory::where('code', $code)->value('id');
            $issue = fn ($customer, $daysAgo, $due, $lines, ?string $override = null) => $billing->issue($billing->createDraft(DocumentType::Invoice, [
                'customer_id' => $customer->id, 'issue_date' => $this->today->subDays($daysAgo)->toDateString(), 'due_date' => $this->today->subDays($daysAgo)->addDays($due)->toDateString(),
            ], $lines), $override);

            $inv['ahmed'] = $issue($c['ahmed'], 19, 7, [
                ['source' => "ticket:{$tickets['ahmed1']->id}", 'description' => 'Air ticket MCT–DXB–MCT · Ahmed Al Farsi', 'quantity' => 1, 'unit_price' => '118.000', 'tax_rate_id' => $zero],
                ['source' => "ticket:{$tickets['ahmed2']->id}", 'description' => 'Air ticket MCT–DXB–MCT · Mariam Al Farsi', 'quantity' => 1, 'unit_price' => '118.000', 'tax_rate_id' => $zero],
                ['description' => 'Service fee', 'service_category_id' => $cat('service_fee'), 'quantity' => 2, 'unit_price' => '5.000', 'tax_rate_id' => $vat],
            ]);
            $inv['oq'] = $issue($c['oq'], 9, 30, [
                ['source' => "ticket:{$tickets['oq']->id}", 'description' => 'Air ticket MCT–LHR–MCT · corporate fare', 'quantity' => 1, 'unit_price' => '485.000', 'tax_rate_id' => $zero],
                ['description' => 'Airport transfer', 'service_category_id' => $cat('transport'), 'quantity' => 1, 'unit_price' => '25.000', 'tax_rate_id' => $vat],
            ]);
            $inv['bank'] = $issue($c['bank'], 35, 15, [   // overdue
                ['description' => 'Salalah team retreat — deposit (50%)', 'service_category_id' => $cat('tour'), 'quantity' => 1, 'unit_price' => '330.000', 'tax_rate_id' => $vat],
            ]);
            $inv['john'] = $issue($c['john'], 6, 3, [       // cancellation fee + insurance, due soon
                ['description' => 'Ticket cancellation fee', 'service_category_id' => $cat('ticket_cancellation'), 'quantity' => 1, 'unit_price' => '35.000', 'tax_rate_id' => $vat],
                ['description' => 'Travel insurance — Travel Shield Worldwide', 'service_category_id' => $cat('insurance'), 'quantity' => 1, 'unit_price' => '14.000', 'tax_rate_id' => $zero],
            ]);
            $inv['sara'] = $issue($c['sara'], 2, 0, [
                ['source' => "ticket:{$tickets['sara']->id}", 'description' => 'Dummy ticket MCT–IST (visa purpose)', 'quantity' => 1, 'unit_price' => '15.000', 'tax_rate_id' => $vat],
            ]);
            $inv['priya'] = $issue($c['priya'], 4, 7, [
                ['description' => 'UAE tourist visa 30 days', 'service_category_id' => $cat('visa'), 'quantity' => 1, 'unit_price' => '38.000', 'tax_rate_id' => $vat],
                ['description' => 'Ticket date change fee', 'service_category_id' => $cat('ticket_change'), 'quantity' => 1, 'unit_price' => '20.000', 'tax_rate_id' => $vat],
            ]);

            // A quotation awaiting the customer, and a draft invoice still being prepared.
            $quote = $billing->createDraft(DocumentType::Quotation, ['customer_id' => $c['sara']->id, 'issue_date' => $this->today->toDateString(), 'valid_until' => $this->today->addDays(14)->toDateString()], [
                ['description' => 'Istanbul & Cappadocia 7 nights — family of 3', 'service_category_id' => $cat('holiday'), 'quantity' => 1, 'unit_price' => '1050.000', 'tax_rate_id' => $vat],
            ]);
            $billing->issue($quote);
            $billing->createDraft(DocumentType::Invoice, ['customer_id' => $c['bank']->id], [
                ['description' => 'Salalah team retreat — balance (50%)', 'service_category_id' => $cat('tour'), 'quantity' => 1, 'unit_price' => '330.000', 'tax_rate_id' => $vat],
            ]);
        });

        // Credit note for the overdue corporate invoice (accountant), and an over-limit invoice with override.
        $this->in('accountant', function () use ($c, &$inv) {
            $billing = app(BillingService::class);
            $billing->issue($billing->createDraft(DocumentType::CreditNote, ['customer_id' => $c['bank']->id, 'related_document_id' => $inv['bank']->id], [
                ['description' => 'Goodwill discount on retreat deposit', 'quantity' => 1, 'unit_price' => '30.000', 'tax_rate_id' => TaxRate::where('code', 'VAT5')->value('id')],
            ]));
            $inv['bank2'] = $billing->issue($billing->createDraft(DocumentType::Invoice, ['customer_id' => $c['bank']->id, 'issue_date' => $this->today->subDays(1)->toDateString()], [
                ['description' => 'Board meeting travel — Riyadh (3 passengers)', 'service_category_id' => ServiceCategory::where('code', 'flight_ticket')->value('id'), 'quantity' => 3, 'unit_price' => '310.000', 'tax_rate_id' => TaxRate::where('code', 'ZERO')->value('id')],
            ]), 'CFO approved by email — payment promised within 15 days.');
        });

        $this->in('cashier', function () use ($c, $inv) {
            $billing = app(BillingService::class);
            $billing->recordReceipt(['customer_id' => $c['ahmed']->id, 'amount' => '246.500', 'method' => 'cash', 'receipt_date' => $this->today->subDays(18)->toDateString()], [['document_id' => $inv['ahmed']->id, 'amount' => '246.500']]);
            $billing->recordReceipt(['customer_id' => $c['oq']->id, 'amount' => '300.000', 'method' => 'bank_transfer', 'reference' => 'BM-TRF-884213', 'receipt_date' => $this->today->subDays(2)->toDateString()], [['document_id' => $inv['oq']->id, 'amount' => '300.000']]);
            $billing->recordReceipt(['customer_id' => $c['priya']->id, 'amount' => '30.000', 'method' => 'card', 'reference' => 'POS 4471', 'receipt_date' => $this->today->subDays(1)->toDateString()], [['document_id' => $inv['priya']->id, 'amount' => '30.000']]);
            $billing->recordReceipt(['customer_id' => $c['sara']->id, 'amount' => '50.000', 'method' => 'cash', 'receipt_date' => $this->today->toDateString()]); // advance, unapplied
        });

        // ------------------------------------------------------------------ supplier bills & payments (accountant)
        $this->in('accountant', function () use ($s) {
            $p = app(PayablesService::class);
            $hotelBill = $p->postBill($p->saveBill(['supplier_id' => $s['hotel']->id, 'supplier_reference' => 'ABB-INV-2026-1187', 'bill_date' => $this->today->subDays(12)->toDateString()],
                [['account_id' => $this->acct('5200'), 'description' => 'Rove Downtown 7 nights — Al Farsi', 'amount' => '315.000']]));
            $tourBill = $p->postBill($p->saveBill(['supplier_id' => $s['tour']->id, 'supplier_reference' => 'SDT-0912', 'bill_date' => $this->today->subDays(20)->toDateString(), 'due_date' => $this->today->subDays(5)->toDateString()],
                [['account_id' => $this->acct('5220'), 'description' => 'Salalah retreat — supplier deposit', 'amount' => '270.000', 'tax_rate_id' => TaxRate::where('code', 'VAT5')->value('id')]]));
            $p->postBill($p->saveBill(['supplier_id' => $s['visa']->id, 'supplier_reference' => 'EVS-5521', 'bill_date' => $this->today->subDays(4)->toDateString()],
                [['account_id' => $this->acct('5210'), 'description' => 'UAE visa processing — P. Menon', 'amount' => '28.000']]));
            $p->recordPayment(['supplier_id' => $s['hotel']->id, 'payment_date' => $this->today->subDays(3)->toDateString(), 'account_id' => $this->acct('1120'), 'amount' => '200.000', 'reference' => 'BM-TRF-884100'],
                [['bill_id' => $hotelBill->id, 'amount' => '200.000']]);
            $p->recordPayment(['supplier_id' => $s['tour']->id, 'payment_date' => $this->today->subDays(8)->toDateString(), 'account_id' => $this->acct('1120'), 'amount' => '283.500', 'reference' => 'BM-TRF-883950'],
                [['bill_id' => $tourBill->id, 'amount' => '283.500']]);
        });

        // ------------------------------------------------------------------ expenses (cashier enters, accountant approves)
        $exp = [];
        $this->in('cashier', function () use ($s, &$exp) {
            $e = app(ExpenseService::class);
            $cat = fn ($code) => ExpenseCategory::where('code', $code)->value('id');
            $bank = $this->acct('1120');
            $cash = $this->acct('1110');
            $mk = fn ($code, $desc, $amount, $days, $method, $from, $extra = []) => $e->saveDraft(array_merge([
                'expense_date' => $this->today->subDays($days)->toDateString(), 'expense_category_id' => $cat($code), 'description' => $desc,
                'currency' => 'OMR', 'amount' => $amount, 'payment_method' => $method, 'paid_from_account_id' => $from,
            ], $extra));
            $exp['rent'] = $e->submit($mk('rent', 'Office rent — November', '450.000', 25, 'bank', $bank, ['paid_to' => 'Al Khuwair Properties', 'reference' => 'RENT-NOV']));
            $exp['salaries'] = $e->submit($mk('salaries', 'Staff salaries — October', '2350.000', 26, 'bank', $bank, ['paid_to' => 'Payroll']));
            $exp['internet'] = $e->submit($mk('internet', 'Omantel business fibre', '35.000', 10, 'credit', null, ['paid_to' => 'Omantel', 'tax_rate_id' => TaxRate::where('code', 'VAT5')->value('id')]));
            $exp['fuel'] = $e->submit($mk('staff_transport', 'Fuel for airport runs', '18.500', 2, 'cash', $cash));
            $exp['stationery'] = $mk('office_supplies', 'Printer toner and paper', '22.000', 0, 'cash', $cash); // draft
        });
        $this->in('accountant', function () use ($exp) {
            $e = app(ExpenseService::class);
            foreach (['rent', 'salaries', 'internet'] as $k) {
                $e->approve($exp[$k]);
            }
            // 'fuel' stays pending verification for the demo.
            RecurringExpense::create([
                'name' => 'Office rent', 'expense_category_id' => ExpenseCategory::where('code', 'rent')->value('id'), 'paid_to' => 'Al Khuwair Properties',
                'description' => 'Monthly office rent', 'currency' => 'OMR', 'amount' => '450.000', 'payment_method' => 'bank', 'paid_from_account_id' => $this->acct('1120'),
                'frequency' => 'monthly', 'day_of_month' => 1, 'start_date' => $this->today->addMonthNoOverflow()->startOfMonth()->toDateString(),
            ]);
            RecurringExpense::create([
                'name' => 'Omantel fibre', 'expense_category_id' => ExpenseCategory::where('code', 'internet')->value('id'), 'paid_to' => 'Omantel',
                'currency' => 'OMR', 'amount' => '35.000', 'payment_method' => 'credit', 'frequency' => 'monthly', 'day_of_month' => 5,
                'start_date' => $this->today->addMonthNoOverflow()->startOfMonth()->addDays(4)->toDateString(),
            ]);
        });

        // ------------------------------------------------------------------ verification: approve most, keep a few pending
        $keepPending = app(TenantContext::class)->run($this->tenant, fn () => [
            SalesDocument::where('customer_id', $c['priya']->id)->where('type', 'invoice')->value('id'),   // Priya's invoice stays pending
        ]);
        $this->approveAllPending(exceptSourceIds: ['sales_document' => $keepPending], keepCategories: ['credit_override']);

        // A fresh entry from the cashier so the queue shows a pending receipt too.
        $this->in('cashier', fn () => app(BillingService::class)->recordReceipt(['customer_id' => $c['john']->id, 'amount' => '20.000', 'method' => 'cash', 'receipt_date' => $this->today->toDateString()]));

        // ------------------------------------------------------------------ in-app notifications
        app(TenantContext::class)->run($this->tenant, fn () => app(FinancialAlerts::class)->scheduledChecks());
    }

    // ======================================================================================

    /** Run $fn inside the demo tenant, signed in as the given demo user (permissions apply). */
    private function in(string $who, callable $fn): mixed
    {
        $user = $this->u[$who] ?? throw new RuntimeException("Unknown demo user {$who}");

        return app(TenantContext::class)->run($this->tenant, function () use ($user, $fn) {
            app(TenantPermissions::class)->forget($user);
            auth()->setUser($user);
            try {
                return $fn();
            } finally {
                auth()->forgetUser();
            }
        });
    }

    private function acct(string $code): int
    {
        return Account::where('code', $code)->value('id') ?? throw new RuntimeException("Account {$code} missing");
    }

    /**
     * Approve pending verification entries as an eligible verifier (accountant, or the admin for the
     * accountant's own entries — nobody approves their own). Credit-override reviews and the listed
     * documents are left pending for the demo queue.
     */
    private function approveAllPending(array $exceptSourceIds = [], array $keepCategories = []): void
    {
        app(TenantContext::class)->run($this->tenant, function () use ($exceptSourceIds, $keepCategories) {
            $gateway = app(PostingGateway::class);
            foreach (PostingRequest::where('status', 'pending')->orderBy('id')->get() as $request) {
                if (in_array($request->category, $keepCategories, true)) {
                    continue;
                }
                if ($request->source_type === (new SalesDocument)->getMorphClass() && in_array($request->source_id, $exceptSourceIds['sales_document'] ?? [], true)) {
                    continue;
                }
                $verifier = (int) $request->created_by === $this->u['accountant']->id ? $this->u['admin'] : $this->u['accountant'];
                app(TenantPermissions::class)->forget($verifier);
                auth()->setUser($verifier);
                $gateway->approve($request);
                auth()->forgetUser();
            }
        });
    }
}
