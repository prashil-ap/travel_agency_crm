<?php

namespace App\Domain\TravelServices\Models;

class Transfer extends ServiceDetail
{
    protected $fillable = ['service_booking_id', 'pickup_location', 'dropoff_location', 'pickup_at', 'vehicle_type', 'passengers', 'driver_details'];

    protected function casts(): array
    {
        return ['pickup_at' => 'datetime', 'passengers' => 'integer'];
    }
}
