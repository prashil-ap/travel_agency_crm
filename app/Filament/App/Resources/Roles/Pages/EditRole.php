<?php

namespace App\Filament\App\Resources\Roles\Pages;

use App\Domain\Staff\Exceptions\StaffChangeNotAllowed;
use App\Domain\Staff\Models\Role;
use App\Domain\Staff\StaffService;
use App\Filament\App\Resources\Roles\Pages\Concerns\HandlesPermissionGroups;
use App\Filament\App\Resources\Roles\RoleResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

/** @property Role $record */
class EditRole extends EditRecord
{
    use HandlesPermissionGroups;

    protected static string $resource = RoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('delete')->color('danger')->icon('heroicon-o-trash')
                ->visible(fn () => RoleResource::canDelete($this->record))
                ->requiresConfirmation()
                ->action(function () {
                    try {
                        app(StaffService::class)->deleteRole(auth()->user(), $this->record);
                        Notification::make()->success()->title(__('Role deleted'))->send();
                        $this->redirect(RoleResource::getUrl('index'));
                    } catch (StaffChangeNotAllowed $e) {
                        Notification::make()->danger()->title(__('Cannot delete role'))->body(__($e->getMessage()))->send();
                    }
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [
            'name' => $this->record->name,
            'description' => $this->record->description,
            'permission_groups' => $this->groupedState($this->record),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $permissions = array_values(array_unique([...$this->collectPermissions($data), ...$this->hiddenPermissions($record)]));

        try {
            app(StaffService::class)->updateRole(auth()->user(), $record, $data['name'] ?? null, $data['description'] ?? null, $permissions);
        } catch (StaffChangeNotAllowed $e) {
            Notification::make()->danger()->title(__('Cannot update role'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }

        return $record->refresh();
    }
}
