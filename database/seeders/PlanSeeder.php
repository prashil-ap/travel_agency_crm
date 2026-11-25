<?php

namespace Database\Seeders;

use App\Domain\Platform\Models\Plan;
use Illuminate\Database\Seeder;

/** Default plan catalogue. Safe to run in any environment (idempotent by code). Prices are editable in the platform panel. */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            ['code' => 'starter', 'name' => 'Starter', 'monthly_price' => '15.000', 'annual_price' => '150.000',
                'max_users' => 3, 'max_branches' => 1, 'max_storage_mb' => 2048, 'sort_order' => 1],
            ['code' => 'professional', 'name' => 'Professional', 'monthly_price' => '35.000', 'annual_price' => '350.000',
                'max_users' => 10, 'max_branches' => 3, 'max_storage_mb' => 10240, 'allows_accounting' => true,
                'allows_advanced_reports' => true, 'sort_order' => 2],
            ['code' => 'business', 'name' => 'Business', 'monthly_price' => '75.000', 'annual_price' => '750.000',
                'max_users' => null, 'max_branches' => null, 'max_storage_mb' => 51200, 'allows_accounting' => true,
                'allows_advanced_reports' => true, 'allows_custom_roles' => true, 'sort_order' => 3],
        ];

        foreach ($plans as $plan) {
            Plan::firstOrCreate(['code' => $plan['code']], $plan);
        }
    }
}
