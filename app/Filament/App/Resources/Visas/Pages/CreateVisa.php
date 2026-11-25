<?php

namespace App\Filament\App\Resources\Visas\Pages;

use App\Filament\App\Support\Services\CreateServiceBooking;
use App\Filament\App\Resources\Visas\VisaResource;

class CreateVisa extends CreateServiceBooking
{
    protected static string $resource = VisaResource::class;
}
