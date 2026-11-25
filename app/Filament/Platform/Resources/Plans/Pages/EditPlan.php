<?php

namespace App\Filament\Platform\Resources\Plans\Pages;

use App\Domain\Modules\Module;
use App\Domain\Platform\Services\PlatformAudit;
use App\Filament\Platform\Resources\Plans\PlanResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPlan extends EditRecord
{
    protected static string $resource = PlanResource::class;

    /** @var list<string> */
    private array $modulesBefore = [];

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['modules'] = array_map(fn (Module $m) => $m->value, $this->record->modules());

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['code']); // permanent identifier

        return $data;
    }

    protected function beforeSave(): void
    {
        $this->modulesBefore = array_map(fn (Module $m) => $m->value, $this->record->modules());
    }

    protected function afterSave(): void
    {
        $this->record->syncModules($this->form->getRawState()['modules'] ?? []);
        $after = array_map(fn (Module $m) => $m->value, $this->record->modules());

        app(PlatformAudit::class)->log('plan.updated', $this->record, properties: array_filter([
            'changes' => array_keys($this->record->getChanges()) ?: null,
            'modules_added' => array_values(array_diff($after, $this->modulesBefore)) ?: null,
            'modules_removed' => array_values(array_diff($this->modulesBefore, $after)) ?: null,
        ]));
    }
}
