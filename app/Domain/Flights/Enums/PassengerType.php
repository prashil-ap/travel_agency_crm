<?php

namespace App\Domain\Flights\Enums;

enum PassengerType: string
{
    use \App\Support\TranslatedLabel;

    case Adult = 'adult';
    case Child = 'child';
    case Infant = 'infant';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }
}
