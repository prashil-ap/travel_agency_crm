<?php

namespace App\Domain\Parties\Enums;

enum PartyStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
