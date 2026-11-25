<?php

namespace App\Filament\App\Resources\Tours\Pages;

use App\Filament\App\Support\Services\CreateServiceBooking;
use App\Filament\App\Resources\Tours\TourResource;

class CreateTour extends CreateServiceBooking
{
    protected static string $resource = TourResource::class;
}
