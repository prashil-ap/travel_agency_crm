<?php

namespace App\Filament\App\Resources\ExchangeRates\Pages;

use App\Domain\MasterData\Services\ExchangeRateService;
use App\Filament\App\Resources\ExchangeRates\ExchangeRateResource;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Exceptions\Halt;
use InvalidArgumentException;

class ManageExchangeRates extends ManageRecords
{
    protected static string $resource = ExchangeRateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Set exchange rate')
                ->modalDescription(__('Entering a rate for a date that already has one replaces it (audited).'))
                ->using(function (array $data) {
                    try {
                        return app(ExchangeRateService::class)->setRate($data['currency'], (string) $data['rate'], $data['effective_date'], $data['notes'] ?? null);
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title(__('Invalid rate'))->body(__($e->getMessage()))->send();

                        throw new Halt;
                    }
                }),
        ];
    }
}
