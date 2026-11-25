<?php

namespace App\Filament\App\Resources\Insurance\Pages;

use App\Filament\App\Support\Services\CreateServiceBooking;
use App\Filament\App\Resources\Insurance\InsuranceResource;

class CreateInsurance extends CreateServiceBooking
{
    protected static string $resource = InsuranceResource::class;
}
