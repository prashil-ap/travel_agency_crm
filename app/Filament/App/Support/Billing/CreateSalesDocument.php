<?php

namespace App\Filament\App\Support\Billing;

use App\Domain\Billing\Services\BillingService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

abstract class CreateSalesDocument extends CreateRecord
{
    protected function handleRecordCreation(array $data): Model
    {
        [$header, $lines] = BillingPages::split($data);

        return BillingPages::attempt(fn () => app(BillingService::class)->createDraft(static::getResource()::documentType(), $header, $lines), 'Cannot save draft');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Draft saved. Review it, then issue.';
    }
}
