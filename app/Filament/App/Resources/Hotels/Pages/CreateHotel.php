<?php

namespace App\Filament\App\Resources\Hotels\Pages;

use App\Filament\App\Support\Services\CreateServiceBooking;
use App\Filament\App\Resources\Hotels\HotelResource;

class CreateHotel extends CreateServiceBooking
{
    protected static string $resource = HotelResource::class;
}
