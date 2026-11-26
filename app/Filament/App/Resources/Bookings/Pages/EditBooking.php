<?php

namespace App\Filament\App\Resources\Bookings\Pages;

use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Services\BookingService;
use App\Filament\App\Resources\Bookings\BookingResource;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class EditBooking extends EditRecord
{
    protected static string $resource = BookingResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(BookingService::class)->update($record, $data);
        } catch (BookingRuleViolation $e) {
            Notification::make()->danger()->title(__('Cannot update booking'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
