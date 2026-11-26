<?php

namespace App\Filament\App\Resources\SupplierPayments\Pages;

use App\Domain\Payables\Services\PayablesService;
use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use App\Filament\App\Resources\SupplierPayments\SupplierPaymentResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateSupplierPayment extends CreateRecord
{
    protected static string $resource = SupplierPaymentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return SupplierBillResource::attempt(fn () => app(PayablesService::class)->recordPayment(
            Arr::only($data, ['supplier_id', 'payment_date', 'account_id', 'currency', 'amount', 'reference', 'notes']),
            array_values($data['allocations'] ?? []),
        ), 'Payment not saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
