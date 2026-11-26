<?php

namespace App\Domain\Platform\Enums;

enum SubscriptionStatus: string
{
    use \App\Support\TranslatedLabel;

    case Trial = 'trial';
    case Active = 'active';
    case Grace = 'grace';
    case Expired = 'expired';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';

    /** Whether the tenant may use the application in this state. */
    public function allowsAccess(): bool
    {
        return in_array($this, [self::Trial, self::Active, self::Grace], true);
    }

    public function color(): string
    {
        return match ($this) {
            self::Trial => 'info',
            self::Active => 'success',
            self::Grace => 'warning',
            self::Expired, self::Suspended, self::Cancelled => 'danger',
        };
    }

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }
}
