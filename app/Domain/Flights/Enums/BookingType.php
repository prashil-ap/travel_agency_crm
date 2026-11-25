<?php

namespace App\Domain\Flights\Enums;

enum BookingType: string
{
    case Flight = 'flight';
    case DummyTicket = 'dummy_ticket';

    public function label(): string
    {
        return match ($this) {
            self::Flight => 'Flight ticket',
            self::DummyTicket => 'Dummy ticket / reservation',
        };
    }
}
