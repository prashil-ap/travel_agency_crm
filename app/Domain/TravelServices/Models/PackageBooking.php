<?php

namespace App\Domain\TravelServices\Models;

/** Tour or holiday package. */
class PackageBooking extends ServiceDetail
{
    protected $fillable = ['service_booking_id', 'package_name', 'destination', 'country', 'adults', 'children', 'inclusions', 'itinerary'];

    protected function casts(): array
    {
        return ['adults' => 'integer', 'children' => 'integer'];
    }
}
