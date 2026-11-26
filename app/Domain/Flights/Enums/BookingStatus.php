<?php

namespace App\Domain\Flights\Enums;

enum BookingStatus: string
{
    use \App\Support\TranslatedLabel;

    case Draft = 'draft';
    case Ticketed = 'ticketed';
    case PartiallyCancelled = 'partially_cancelled';
    case Cancelled = 'cancelled';

    public function englishLabel(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Ticketed => 'Ticketed',
            self::PartiallyCancelled => 'Partially cancelled',
            self::Cancelled => 'Cancelled',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Ticketed => 'success',
            self::PartiallyCancelled => 'warning',
            self::Cancelled => 'danger',
        };
    }
}
