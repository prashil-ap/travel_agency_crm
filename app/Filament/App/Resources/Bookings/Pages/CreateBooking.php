<?php

namespace App\Filament\App\Resources\Bookings\Pages;

use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Services\BookingService;
use App\Filament\App\Resources\Bookings\BookingResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateBooking extends CreateRecord
{
    protected static string $resource = BookingResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(BookingService::class)->create($data);
        } catch (BookingRuleViolation $e) {
            Notification::make()->danger()->title(__('Cannot create booking'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
