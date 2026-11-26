<?php

namespace App\Domain\Parties\Enums;

enum PartyStatus: string
{
    use \App\Support\TranslatedLabel;

    case Active = 'active';
    case Inactive = 'inactive';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }
}
