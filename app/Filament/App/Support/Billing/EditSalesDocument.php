<?php

namespace App\Filament\App\Support\Billing;

use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Services\BillingService;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/** @property SalesDocument $record */
abstract class EditSalesDocument extends EditRecord
{
    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return array_merge($data, [
            'issue_date' => $this->record->issue_date?->toDateString(),
            'due_date' => $this->record->due_date?->toDateString(),
            'valid_until' => $this->record->valid_until?->toDateString(),
            'lines' => BillingPages::lineState($this->record->load('lines')),
            'booking_items' => [],
        ]);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        [$header, $lines] = BillingPages::split($data);

        return BillingPages::attempt(fn () => app(BillingService::class)->updateDraft($record, $header, $lines), 'Cannot save draft');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
