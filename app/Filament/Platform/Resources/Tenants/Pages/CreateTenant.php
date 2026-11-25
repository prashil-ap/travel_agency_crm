<?php

namespace App\Filament\Platform\Resources\Tenants\Pages;

use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\TenantAdministration;
use App\Filament\Platform\Resources\Tenants\TenantResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(TenantAdministration::class)->onboard(
            Arr::only($data, ['name', 'slug', 'legal_name', 'country_code', 'timezone', 'base_currency', 'default_locale']),
            Plan::findOrFail($data['plan_id']),
            ['name' => $data['owner_name'], 'email' => $data['owner_email'], 'password' => $data['owner_password'] ?? null],
        );
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
