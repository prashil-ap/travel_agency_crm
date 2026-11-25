<?php

namespace App\Filament\App\Resources\Hotels\Pages;

use App\Filament\App\Support\Services\ViewServiceBooking;
use App\Filament\App\Resources\Hotels\HotelResource;

class ViewHotel extends ViewServiceBooking
{
    protected static string $resource = HotelResource::class;
}
