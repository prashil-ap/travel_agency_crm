<?php

namespace App\Filament\App\Resources\Transfers\Pages;

use App\Filament\App\Support\Services\CreateServiceBooking;
use App\Filament\App\Resources\Transfers\TransferResource;

class CreateTransfer extends CreateServiceBooking
{
    protected static string $resource = TransferResource::class;
}
