<?php

namespace App\Domain\TravelServices\Enums;

enum ServiceStatus: string
{
    use \App\Support\TranslatedLabel;

    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Confirmed => 'info',
            self::Completed => 'success',
            self::Cancelled => 'danger',
            self::Refunded => 'warning',
        };
    }

    /** Still editable and cancellable. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Pending, self::Confirmed], true);
    }

    /** Allowed manual (non-financial) transitions. */
    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Pending => $to === self::Confirmed,
            self::Confirmed => in_array($to, [self::Pending, self::Completed], true),
            default => false,
        };
    }
}
