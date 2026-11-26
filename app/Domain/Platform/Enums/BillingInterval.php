<?php

namespace App\Domain\Platform\Enums;

use Carbon\CarbonInterface;

enum BillingInterval: string
{
    use \App\Support\TranslatedLabel;

    case Monthly = 'monthly';
    case Annual = 'annual';

    public function addTo(CarbonInterface $date): CarbonInterface
    {
        return match ($this) {
            self::Monthly => $date->copy()->addMonthNoOverflow(),
            self::Annual => $date->copy()->addYearNoOverflow(),
        };
    }

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }
}
