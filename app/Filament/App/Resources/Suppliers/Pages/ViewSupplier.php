<?php

namespace App\Filament\App\Resources\Suppliers\Pages;

use App\Domain\Audit\AuditLogger;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\ViewRecord;

class ViewSupplier extends ViewRecord
{
    protected static string $resource = SupplierResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            DeleteAction::make()->after(fn () => app(AuditLogger::class)->log('supplier.deleted', $this->record)),
            RestoreAction::make()->after(fn () => app(AuditLogger::class)->log('supplier.restored', $this->record)),
        ];
    }
}
