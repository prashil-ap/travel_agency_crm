<?php

namespace Database\Factories;

use App\Domain\Platform\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Plan> */
class PlanFactory extends Factory
{
    protected $model = Plan::class;

    public function definition(): array
    {
        return [
            'code' => 'plan-'.Str::lower(Str::random(8)),
            'name' => fake()->randomElement(['Starter', 'Professional', 'Business']).' '.fake()->unique()->numberBetween(1, 99999),
            'monthly_price' => '25.000',
            'annual_price' => '250.000',
            'currency' => 'OMR',
            'trial_days' => 14,
            'grace_days' => 7,
            'max_users' => 5,
            'max_branches' => 1,
            'max_storage_mb' => 1024,
        ];
    }
}
