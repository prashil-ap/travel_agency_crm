<?php

namespace App\Domain\Flights\Enums;

enum BookingType: string
{
    use \App\Support\TranslatedLabel;

    case Flight = 'flight';
    case DummyTicket = 'dummy_ticket';

    public function englishLabel(): string
    {
        return match ($this) {
            self::Flight => 'Flight ticket',
            self::DummyTicket => 'Dummy ticket / reservation',
        };
    }
}
