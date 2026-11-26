<?php

namespace App\Domain\Expenses\Enums;

enum Frequency: string
{
    use \App\Support\TranslatedLabel;

    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Yearly = 'yearly';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }

    public function next(\Carbon\CarbonInterface $date, ?int $dayOfMonth = null): \Carbon\CarbonInterface
    {
        $next = match ($this) {
            self::Weekly => $date->copy()->addWeek(),
            self::Monthly => $date->copy()->addMonthNoOverflow(),
            self::Quarterly => $date->copy()->addMonthsNoOverflow(3),
            self::Yearly => $date->copy()->addYearNoOverflow(),
        };

        if ($dayOfMonth && $this !== self::Weekly) {
            $next = $next->copy()->day(min($dayOfMonth, $next->daysInMonth));
        }

        return $next;
    }
}
