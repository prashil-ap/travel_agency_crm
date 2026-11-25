<?php

namespace App\Domain\Flights\Enums;

enum TripType: string
{
    case OneWay = 'one_way';
    case Return = 'return';
    case MultiCity = 'multi_city';

    public function label(): string
    {
        return match ($this) {
            self::OneWay => 'One way',
            self::Return => 'Return',
            self::MultiCity => 'Multi-city',
        };
    }
}
