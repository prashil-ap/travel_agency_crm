<?php

namespace App\Filament\App\Resources\Roles\Pages;

use App\Domain\Staff\Exceptions\StaffChangeNotAllowed;
use App\Domain\Staff\StaffService;
use App\Filament\App\Resources\Roles\Pages\Concerns\HandlesPermissionGroups;
use App\Filament\App\Resources\Roles\RoleResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateRole extends CreateRecord
{
    use HandlesPermissionGroups;

    protected static string $resource = RoleResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(StaffService::class)->createRole(auth()->user(), $data['name'], $data['description'] ?? null, $this->collectPermissions($data));
        } catch (StaffChangeNotAllowed $e) {
            Notification::make()->danger()->title(__('Cannot create role'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
