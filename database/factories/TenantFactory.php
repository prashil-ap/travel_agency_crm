<?php

namespace Database\Factories;

use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Tenant> */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'status' => TenantStatus::Active,
            'timezone' => 'Asia/Muscat',
            'base_currency' => 'OMR',
            'default_locale' => 'en',
            'country_code' => 'OM',
        ];
    }

    public function suspended(): static
    {
        return $this->state(['status' => TenantStatus::Suspended, 'suspended_at' => now()]);
    }
}
