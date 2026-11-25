<?php

namespace App\Filament\App\Resources\Suppliers\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSupplier extends CreateRecord
{
    protected static string $resource = SupplierResource::class;

    protected function afterCreate(): void
    {
        app(AuditLogger::class)->log('supplier.created', $this->record, null, ['code' => $this->record->code, 'name' => $this->record->name]);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
