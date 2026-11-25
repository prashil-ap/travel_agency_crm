<?php

namespace App\Filament\App\Resources\Tours\Pages;

use App\Filament\App\Support\Services\EditServiceBooking;
use App\Filament\App\Resources\Tours\TourResource;

class EditTour extends EditServiceBooking
{
    protected static string $resource = TourResource::class;
}
