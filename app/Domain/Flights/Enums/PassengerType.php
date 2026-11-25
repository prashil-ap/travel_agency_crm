<?php

namespace App\Domain\Flights\Enums;

enum PassengerType: string
{
    case Adult = 'adult';
    case Child = 'child';
    case Infant = 'infant';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
