<?php

namespace App\Domain\Parties\Enums;

enum CustomerType: string
{
    use \App\Support\TranslatedLabel;

    case Individual = 'individual';
    case Corporate = 'corporate';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }
}
