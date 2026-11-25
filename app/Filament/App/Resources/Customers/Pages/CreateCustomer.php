<?php

namespace App\Filament\App\Resources\Customers\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    protected function afterCreate(): void
    {
        app(AuditLogger::class)->log('customer.created', $this->record, null, ['code' => $this->record->code, 'name' => $this->record->name]);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
