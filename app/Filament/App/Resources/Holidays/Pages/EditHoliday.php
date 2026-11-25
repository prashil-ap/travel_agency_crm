<?php

namespace App\Filament\App\Resources\Holidays\Pages;

use App\Filament\App\Support\Services\EditServiceBooking;
use App\Filament\App\Resources\Holidays\HolidayResource;

class EditHoliday extends EditServiceBooking
{
    protected static string $resource = HolidayResource::class;
}
