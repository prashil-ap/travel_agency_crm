<?php

namespace App\Filament\App\Resources\SupplierBills\Pages;

use App\Domain\Payables\Services\PayablesService;
use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSupplierBill extends CreateRecord
{
    protected static string $resource = SupplierBillResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return SupplierBillResource::attempt(fn () => app(PayablesService::class)->saveBill($data, array_values($data['lines'] ?? [])), 'Bill not saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
