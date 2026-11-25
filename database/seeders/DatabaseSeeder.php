<?php

namespace Database\Seeders;

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * LOCAL DEVELOPMENT DATA ONLY. Refuses to run in production.
     * Dev logins (password for all: "password"):
     *   platform@example.test     -> /platform  (Super Admin, no tenant access)
     *   support@example.test      -> /platform  (Platform Support Admin, read-only)
     *   billing@example.test      -> /platform  (Subscription Administrator)
     *   owner@alpha.test          -> /app/alpha-travel  (active Professional plan)
     *   owner@beta.test           -> /app/beta-tours    (trial)
     */
    public function run(): void
    {
        $this->call([ReferenceDataSeeder::class, PlanSeeder::class]);

        if (app()->isProduction()) {
            $this->command?->warn('Skipping development users/tenants in production.');

            return;
        }

        foreach ([
            ['platform@example.test', 'Platform Admin', PlatformRole::SuperAdmin],
            ['support@example.test', 'Support Admin', PlatformRole::SupportAdmin],
            ['billing@example.test', 'Subscription Admin', PlatformRole::SubscriptionAdmin],
        ] as [$email, $name, $role]) {
            $user = User::updateOrCreate(['email' => $email], ['name' => $name, 'password' => 'password']);
            $user->forceFill(['platform_role' => $role])->save();
        }

        $subscriptions = app(SubscriptionService::class);

        foreach ([
            ['Alpha Travel', 'alpha-travel', 'owner@alpha.test', 'professional', true],
            ['Beta Tours', 'beta-tours', 'owner@beta.test', 'starter', false],
        ] as [$name, $slug, $email, $planCode, $paid]) {
            $tenant = Tenant::updateOrCreate(['slug' => $slug], ['name' => $name]);
            $owner = User::updateOrCreate(['email' => $email], ['name' => "$name Owner", 'password' => 'password']);
            $tenant->users()->syncWithoutDetaching([$owner->id => ['is_active' => true, 'is_owner' => true]]);

            if (! $tenant->currentSubscription()->exists()) {
                $plan = Plan::where('code', $planCode)->firstOrFail();
                $paid
                    ? $subscriptions->activate($tenant, $plan, BillingInterval::Monthly)
                    : $subscriptions->startTrial($tenant, $plan);
            }
        }

        \Illuminate\Support\Facades\Artisan::call('tenants:provision');

        // Sample customers and suppliers for Alpha Travel (only if it has none yet).
        $alpha = Tenant::where('slug', 'alpha-travel')->first();
        app(\App\Domain\Tenancy\TenantContext::class)->run($alpha, function () {
            if (\App\Domain\Parties\Models\Customer::exists()) {
                return;
            }
            \App\Domain\Parties\Models\Customer::factory()->count(5)->create()
                ->each(fn ($c) => $c->travellers()->create(['first_name' => fake()->firstName(), 'last_name' => fake()->lastName(), 'nationality' => 'OM']));
            \App\Domain\Parties\Models\Customer::factory()->corporate()->count(2)->create()
                ->each(fn ($c) => $c->contacts()->create(['name' => fake()->name(), 'position' => 'Travel coordinator', 'is_primary' => true]));
            \App\Domain\Parties\Models\Supplier::factory()->count(3)->create();
        });

        // One sample ticketed booking (services enforce permissions, so act as the owner).
        app(\App\Domain\Tenancy\TenantContext::class)->run($alpha, function () {
            if (\App\Domain\Flights\Models\Booking::exists()) {
                return;
            }
            auth()->setUser(User::where('email', 'owner@alpha.test')->first());
            $airport = fn ($c) => \App\Domain\MasterData\Models\Airport::where('iata_code', $c)->value('id');
            $wy = \App\Domain\MasterData\Models\Airline::where('iata_code', 'WY')->value('id');
            $customer = \App\Domain\Parties\Models\Customer::first();

            $booking = app(\App\Domain\Flights\Services\BookingService::class)->create([
                'customer_id' => $customer->id, 'pnr' => 'WY7Q2K', 'booking_date' => now()->toDateString(), 'supplier_id' => \App\Domain\Parties\Models\Supplier::value('id'),
            ]);
            $pax = app(\App\Domain\Flights\Services\BookingService::class)->addPassenger($booking, ['traveller_id' => $customer->travellers()->value('id')]);
            $out = now()->addDays(20)->setTime(8, 0);
            app(\App\Domain\Flights\Services\TicketService::class)->issue($booking, [
                'passenger_id' => $pax->id, 'airline_id' => $wy, 'ticket_number' => '910'.random_int(1000000000, 9999999999),
                'currency' => 'OMR', 'purchase_cost' => '95.500', 'selling_price' => '112.000', 'baggage_allowance' => '30 kg',
            ], [
                ['airline_id' => $wy, 'flight_number' => 'WY601', 'departure_airport_id' => $airport('MCT'), 'arrival_airport_id' => $airport('DXB'),
                    'departure_at' => $out->format('Y-m-d H:i'), 'arrival_at' => $out->copy()->addMinutes(75)->format('Y-m-d H:i'), 'booking_class' => 'Y'],
                ['airline_id' => $wy, 'flight_number' => 'WY606', 'departure_airport_id' => $airport('DXB'), 'arrival_airport_id' => $airport('MCT'),
                    'departure_at' => $out->copy()->addDays(7)->setTime(20, 0)->format('Y-m-d H:i'), 'arrival_at' => $out->copy()->addDays(7)->setTime(21, 10)->format('Y-m-d H:i'), 'booking_class' => 'Y'],
            ]);
            auth()->forgetUser();
        });

        // Sample hotel and visa for Alpha Travel (Professional plan includes both modules).
        app(\App\Domain\Tenancy\TenantContext::class)->run($alpha, function () {
            if (\App\Domain\TravelServices\Models\ServiceBooking::exists()) {
                return;
            }
            auth()->setUser(User::where('email', 'owner@alpha.test')->first());
            $svc = app(\App\Domain\TravelServices\Services\ServiceBookingService::class);
            $customer = \App\Domain\Parties\Models\Customer::first();
            $in = now()->addDays(20)->toDateString();

            $svc->create(\App\Domain\Modules\Module::Hotels,
                ['customer_id' => $customer->id, 'service_date' => $in, 'end_date' => now()->addDays(23)->toDateString(), 'purchase_cost' => '135.000', 'selling_price' => '162.000'],
                ['hotel_name' => 'Rove Downtown', 'city' => 'Dubai', 'country' => 'AE', 'rooms' => 1, 'adults' => 2, 'board_basis' => 'BB']);
            $svc->create(\App\Domain\Modules\Module::Visas,
                ['customer_id' => $customer->id, 'service_date' => now()->toDateString(), 'purchase_cost' => '25.000', 'selling_price' => '35.000'],
                ['applicant_name' => $customer->name, 'destination_country' => 'AE', 'visa_type' => 'Tourist 30 days', 'entry_type' => 'single',
                    'application_date' => now()->toDateString(), 'required_documents' => [['name' => 'Passport copy', 'received' => true], ['name' => 'Photo', 'received' => false]]]);
            auth()->forgetUser();
        });

        // Sample invoice for the demo ticket, partly paid.
        app(\App\Domain\Tenancy\TenantContext::class)->run($alpha, function () {
            if (\App\Domain\Billing\Models\SalesDocument::exists()) {
                return;
            }
            auth()->setUser(User::where('email', 'owner@alpha.test')->first());
            app(\App\Domain\Billing\Services\BillingSettings::class)->update(['vat_number' => 'OM1100000000', 'address' => 'Ruwi, Muscat, Oman', 'phone' => '+968 2400 0000']);
            $ticket = \App\Domain\Flights\Models\Ticket::first();
            $customerId = $ticket->booking->customer_id;
            $billing = app(\App\Domain\Billing\Services\BillingService::class);
            $items = app(\App\Domain\Billing\Services\BillableItems::class)->forCustomer($customerId, 'OMR');

            $invoice = $billing->issue($billing->createDraft(\App\Domain\Billing\Enums\DocumentType::Invoice, ['customer_id' => $customerId], [
                ['source' => "ticket:{$ticket->id}", 'description' => $items["ticket:{$ticket->id}"]['description'], 'quantity' => 1, 'unit_price' => $ticket->selling_price,
                    'tax_rate_id' => \App\Domain\Billing\Models\TaxRate::where('code', 'ZERO')->value('id')],
                ['description' => 'Service fee', 'quantity' => 1, 'unit_price' => '5.000', 'tax_rate_id' => \App\Domain\Billing\Models\TaxRate::where('code', 'VAT5')->value('id')],
            ]));
            $billing->recordReceipt(['customer_id' => $customerId, 'amount' => '50.000', 'method' => 'cash'], [['document_id' => $invoice->id, 'amount' => '50.000']]);
            auth()->forgetUser();
        });
    }
}
