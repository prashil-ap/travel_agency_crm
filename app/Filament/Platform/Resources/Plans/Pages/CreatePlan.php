<?php

namespace App\Filament\Platform\Resources\Plans\Pages;

use App\Domain\Modules\Module;
use App\Domain\Platform\Services\PlatformAudit;
use App\Filament\Platform\Resources\Plans\PlanResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePlan extends CreateRecord
{
    protected static string $resource = PlanResource::class;

    protected function afterCreate(): void
    {
        $this->record->syncModules($this->form->getRawState()['modules'] ?? []);

        app(PlatformAudit::class)->log('plan.created', $this->record, properties: [
            'code' => $this->record->code,
            'modules' => array_map(fn (Module $m) => $m->value, $this->record->modules()),
        ]);
    }
}
