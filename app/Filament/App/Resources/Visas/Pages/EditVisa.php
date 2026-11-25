<?php

namespace App\Filament\App\Resources\Visas\Pages;

use App\Filament\App\Support\Services\EditServiceBooking;
use App\Filament\App\Resources\Visas\VisaResource;

class EditVisa extends EditServiceBooking
{
    protected static string $resource = VisaResource::class;
}
