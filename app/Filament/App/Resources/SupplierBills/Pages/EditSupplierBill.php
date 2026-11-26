<?php

namespace App\Filament\App\Resources\SupplierBills\Pages;

use App\Domain\Payables\Services\PayablesService;
use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSupplierBill extends EditRecord
{
    protected static string $resource = SupplierBillResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lines'] = $this->record->lines->map(fn ($l) => $l->only(['account_id', 'description', 'amount', 'tax_rate_id']))->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return SupplierBillResource::attempt(fn () => app(PayablesService::class)->saveBill($data, array_values($data['lines'] ?? []), $record), 'Bill not saved');
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
