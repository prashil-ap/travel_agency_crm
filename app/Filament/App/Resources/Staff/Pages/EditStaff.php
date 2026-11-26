<?php

namespace App\Filament\App\Resources\Staff\Pages;

use App\Domain\Platform\Exceptions\PlanLimitExceeded;
use App\Domain\Staff\Exceptions\StaffChangeNotAllowed;
use App\Domain\Staff\StaffService;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\Staff\StaffResource;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

/** @property User $record */
class EditStaff extends EditRecord
{
    protected static string $resource = StaffResource::class;

    public function getTitle(): string
    {
        return $this->record->name.' · '.$this->record->email;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('deactivate')->color('danger')->icon('heroicon-o-user-minus')
                ->visible(fn () => $this->isActiveMember())
                ->requiresConfirmation()
                ->modalDescription(__('The person loses access to this organisation immediately. Their history is kept.'))
                ->action(fn () => $this->attempt('Staff member deactivated', fn (StaffService $s) => $s->deactivate(auth()->user(), $this->record))),
            Action::make('reactivate')->color('success')->icon('heroicon-o-user-plus')
                ->visible(fn () => ! $this->isActiveMember())
                ->requiresConfirmation()
                ->action(fn () => $this->attempt('Staff member reactivated', fn (StaffService $s) => $s->reactivate(auth()->user(), $this->record))),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return ['role_ids' => $this->record->roles()->where('roles.tenant_id', app(TenantContext::class)->id())->pluck('roles.id')->all()];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(StaffService::class)->setRoles(auth()->user(), $record, array_map('intval', $data['role_ids']));
        } catch (StaffChangeNotAllowed $e) {
            Notification::make()->danger()->title(__('Cannot change roles'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }

        return $record;
    }

    private function isActiveMember(): bool
    {
        return (bool) $this->record->tenants()->whereKey(app(TenantContext::class)->id())->first()?->pivot->is_active;
    }

    private function attempt(string $success, Closure $callback): void
    {
        try {
            app()->call($callback);
            Notification::make()->success()->title($success)->send();
        } catch (StaffChangeNotAllowed|PlanLimitExceeded $e) {
            Notification::make()->danger()->title(__('Action not allowed'))->body(__($e->getMessage()))->send();
        }
    }
}
