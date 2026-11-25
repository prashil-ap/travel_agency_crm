<?php

namespace App\Filament\App\Resources\Holidays\Pages;

use App\Filament\App\Support\Services\ViewServiceBooking;
use App\Filament\App\Resources\Holidays\HolidayResource;

class ViewHoliday extends ViewServiceBooking
{
    protected static string $resource = HolidayResource::class;
}
