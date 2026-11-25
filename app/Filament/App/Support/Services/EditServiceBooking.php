<?php

namespace App\Filament\App\Support\Services;

use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Services\ServiceBookingService;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/** @property ServiceBooking $record */
abstract class EditServiceBooking extends EditRecord
{
    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $detail = $this->record->detail();
        $values = $detail ? Arr::only($detail->attributesToArray() + ['passport_number' => $detail->passport_number ?? null], $detail->getFillable()) : [];

        return array_merge(Arr::only($data, ServicePages::CORE_KEYS), [
            'service_date' => $this->record->service_date?->toDateString(),
            'end_date' => $this->record->end_date?->toDateString(),
            'detail' => array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i') : $v, $values),
        ]);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        [$core, $detail] = ServicePages::split($data);
        unset($core['customer_id']);

        return ServicePages::attempt(fn () => app(ServiceBookingService::class)->update($record, $core, $detail), 'Cannot update booking');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
