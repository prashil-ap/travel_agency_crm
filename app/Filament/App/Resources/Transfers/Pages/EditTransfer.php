<?php

namespace App\Filament\App\Resources\Transfers\Pages;

use App\Filament\App\Support\Services\EditServiceBooking;
use App\Filament\App\Resources\Transfers\TransferResource;

class EditTransfer extends EditServiceBooking
{
    protected static string $resource = TransferResource::class;
}
