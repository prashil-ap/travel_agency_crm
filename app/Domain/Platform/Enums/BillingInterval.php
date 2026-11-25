<?php

namespace App\Domain\Platform\Enums;

use Carbon\CarbonInterface;

enum BillingInterval: string
{
    case Monthly = 'monthly';
    case Annual = 'annual';

    public function addTo(CarbonInterface $date): CarbonInterface
    {
        return match ($this) {
            self::Monthly => $date->copy()->addMonthNoOverflow(),
            self::Annual => $date->copy()->addYearNoOverflow(),
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
