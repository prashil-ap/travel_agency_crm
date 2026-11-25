<?php

namespace App\Filament\App\Resources\Receipts\Pages;

use App\Domain\Billing\Services\BillingService;
use App\Filament\App\Resources\Receipts\ReceiptResource;
use App\Filament\App\Support\Billing\BillingPages;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateReceipt extends CreateRecord
{
    protected static string $resource = ReceiptResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return BillingPages::attempt(fn () => app(BillingService::class)->recordReceipt(
            Arr::only($data, ['customer_id', 'receipt_date', 'currency', 'amount', 'method', 'reference', 'notes']),
            array_values($data['allocations'] ?? []),
        ), 'Receipt not saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
