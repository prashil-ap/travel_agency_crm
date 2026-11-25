<?php

namespace App\Filament\App\Resources\Hotels\Pages;

use App\Filament\App\Support\Services\EditServiceBooking;
use App\Filament\App\Resources\Hotels\HotelResource;

class EditHotel extends EditServiceBooking
{
    protected static string $resource = HotelResource::class;
}
