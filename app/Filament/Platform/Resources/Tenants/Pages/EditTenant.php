<?php

namespace App\Filament\Platform\Resources\Tenants\Pages;

use App\Domain\Platform\Services\PlatformAudit;
use App\Filament\Platform\Resources\Tenants\TenantResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['slug']); // slug is permanent (workspace URL)

        return $data;
    }

    protected function afterSave(): void
    {
        app(PlatformAudit::class)->log('tenant.updated', $this->getRecord(), properties: ['changes' => array_keys($this->getRecord()->getChanges())]);
    }
}
