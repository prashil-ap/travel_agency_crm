<?php

namespace App\Filament\App\Resources\Staff\Pages;

use App\Domain\Platform\Exceptions\PlanLimitExceeded;
use App\Domain\Staff\Exceptions\StaffChangeNotAllowed;
use App\Domain\Staff\StaffService;
use App\Filament\App\Resources\Staff\StaffResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

class CreateStaff extends CreateRecord
{
    protected static string $resource = StaffResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(StaffService::class)->addStaff(
                auth()->user(), $data['name'], $data['email'], $data['password'] ?? null, array_map('intval', $data['role_ids']),
            );
        } catch (StaffChangeNotAllowed|PlanLimitExceeded $e) {
            Notification::make()->danger()->title(__('Cannot add staff member'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
