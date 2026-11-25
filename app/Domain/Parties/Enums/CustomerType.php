<?php

namespace App\Domain\Parties\Enums;

enum CustomerType: string
{
    case Individual = 'individual';
    case Corporate = 'corporate';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
