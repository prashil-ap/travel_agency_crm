<?php

namespace App\Filament\App\Resources\Transfers\Pages;

use App\Filament\App\Support\Services\ViewServiceBooking;
use App\Filament\App\Resources\Transfers\TransferResource;

class ViewTransfer extends ViewServiceBooking
{
    protected static string $resource = TransferResource::class;
}
