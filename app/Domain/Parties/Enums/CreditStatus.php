<?php

namespace App\Domain\Parties\Enums;

enum CreditStatus: string
{
    case Active = 'active';
    case OnHold = 'on_hold';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::OnHold => 'On hold',
            self::Blocked => 'Blocked',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::OnHold => 'warning',
            self::Blocked => 'danger',
        };
    }
}
