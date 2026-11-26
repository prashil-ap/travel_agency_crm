<?php

namespace App\Domain\Flights\Enums;

enum TicketEventType: string
{
    use \App\Support\TranslatedLabel;

    case Issued = 'issued';
    case Updated = 'updated';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case Reissued = 'reissued';
    case DateChanged = 'date_changed';
    case Voided = 'voided';

    public function englishLabel(): string
    {
        return match ($this) {
            self::DateChanged => 'Date change',
            default => ucfirst($this->value),
        };
    }
}
