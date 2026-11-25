<?php

namespace App\Filament\App\Resources\Customers\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\Customers\CustomerResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    protected static string $resource = CustomerResource::class;

    private array $before = [];

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function beforeSave(): void
    {
        $this->before = $this->record->getOriginal();
    }

    protected function afterSave(): void
    {
        $changes = $this->record->getChanges();
        unset($changes['updated_at']);
        if ($changes) {
            app(AuditLogger::class)->log('customer.updated', $this->record,
                array_intersect_key($this->before, $changes), $changes);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
