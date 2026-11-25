<?php

namespace App\Filament\App\Resources\Holidays\Pages;

use App\Filament\App\Support\Services\CreateServiceBooking;
use App\Filament\App\Resources\Holidays\HolidayResource;

class CreateHoliday extends CreateServiceBooking
{
    protected static string $resource = HolidayResource::class;
}
