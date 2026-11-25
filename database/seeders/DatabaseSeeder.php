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
    }
}
