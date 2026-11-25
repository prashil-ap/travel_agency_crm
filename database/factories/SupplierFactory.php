<?php

namespace Database\Factories;

use App\Domain\Parties\Enums\SupplierType;
use App\Domain\Parties\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Supplier> Requires a tenant context. */
class SupplierFactory extends Factory
{
    protected $model = Supplier::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'type' => SupplierType::Consolidator,
            'contact_person' => fake()->name(),
            'phone' => '+968 2'.fake()->numerify('#######'),
            'email' => fake()->unique()->companyEmail(),
            'country' => 'OM',
            'payment_terms_days' => 30,
        ];
    }
}
