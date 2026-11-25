<?php

namespace App\Filament\App\Support\Services;

use App\Domain\TravelServices\Services\ServiceBookingService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

abstract class CreateServiceBooking extends CreateRecord
{
    protected function handleRecordCreation(array $data): Model
    {
        [$core, $detail] = ServicePages::split($data);

        return ServicePages::attempt(fn () => app(ServiceBookingService::class)
            ->create(static::getResource()::module(), $core, $detail), 'Cannot create booking');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
