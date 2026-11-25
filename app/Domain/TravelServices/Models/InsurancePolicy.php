<?php

namespace App\Domain\TravelServices\Models;

class InsurancePolicy extends ServiceDetail
{
    protected $fillable = ['service_booking_id', 'policy_number', 'plan_name', 'coverage_area', 'insured_count'];

    protected function casts(): array
    {
        return ['insured_count' => 'integer'];
    }
}
