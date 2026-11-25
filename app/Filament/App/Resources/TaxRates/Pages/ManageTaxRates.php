<?php

namespace App\Filament\App\Resources\TaxRates\Pages;

use App\Domain\Billing\Models\TaxRate;
use App\Filament\App\Resources\TaxRates\TaxRateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageTaxRates extends ManageRecords
{
    protected static string $resource = TaxRateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->after(fn (TaxRate $record) => TaxRateResource::singleDefault($record))];
    }
}
