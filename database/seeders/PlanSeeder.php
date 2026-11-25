<?php

namespace Database\Seeders;

use App\Domain\Modules\Module;
use App\Domain\Platform\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * Default plan catalogue. Safe in any environment: creates missing plans only and never
 * overwrites prices or modules an administrator has edited.
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                ['code' => 'starter', 'name' => 'Starter', 'monthly_price' => '15.000', 'annual_price' => '150.000',
                    'max_users' => 3, 'max_branches' => 1, 'max_storage_mb' => 2048, 'sort_order' => 1],
                [Module::Expenses, Module::Suppliers],
            ],
            [
                ['code' => 'professional', 'name' => 'Professional', 'monthly_price' => '35.000', 'annual_price' => '350.000',
                    'max_users' => 10, 'max_branches' => 3, 'max_storage_mb' => 10240, 'sort_order' => 2],
                [Module::Hotels, Module::Visas, Module::Tours, Module::Suppliers, Module::Expenses, Module::Accounting, Module::Credit],
            ],
            [
                ['code' => 'business', 'name' => 'Business', 'monthly_price' => '75.000', 'annual_price' => '750.000',
                    'max_users' => null, 'max_branches' => null, 'max_storage_mb' => 51200, 'allows_custom_roles' => true, 'sort_order' => 3],
                Module::optional(),
            ],
        ];

        foreach ($plans as [$attributes, $modules]) {
            $plan = Plan::firstOrCreate(['code' => $attributes['code']], $attributes);

            if ($plan->wasRecentlyCreated) {
                $plan->syncModules($modules);
            }
        }
    }
}
