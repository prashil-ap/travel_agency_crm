<?php

namespace Database\Factories;

use App\Domain\Parties\Enums\CustomerType;
use App\Domain\Parties\Models\Customer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Customer> Requires a tenant context. */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'type' => CustomerType::Individual,
            'name' => fake()->name(),
            'phone' => '+968 9'.fake()->numerify('#######'),
            'email' => fake()->unique()->safeEmail(),
            'nationality' => 'OM',
            'country' => 'OM',
            'city' => 'Muscat',
        ];
    }

    public function corporate(): static
    {
        return $this->state(fn () => [
            'type' => CustomerType::Corporate,
            'name' => fake()->company(),
            'cr_number' => fake()->numerify('1######'),
            'tax_number' => 'OM'.fake()->numerify('##########'),
            'nationality' => null,
        ]);
    }
}
