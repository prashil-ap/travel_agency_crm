<?php

namespace App\Filament\App\Resources\Suppliers\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditSupplier extends EditRecord
{
    protected static string $resource = SupplierResource::class;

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
            $old = array_intersect_key($this->before, $changes);
            if (array_key_exists('bank_details', $changes)) { // never write sensitive values to the audit log
                $changes['bank_details'] = '[changed]';
                $old['bank_details'] = '[redacted]';
            }
            app(AuditLogger::class)->log('supplier.updated', $this->record, $old, $changes);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
