<?php

namespace App\Filament\App\Resources\Tours\Pages;

use App\Filament\App\Support\Services\ViewServiceBooking;
use App\Filament\App\Resources\Tours\TourResource;

class ViewTour extends ViewServiceBooking
{
    protected static string $resource = TourResource::class;
}
