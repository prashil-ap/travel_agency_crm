<?php

namespace App\Domain\Flights\Enums;

enum TicketStatus: string
{
    use \App\Support\TranslatedLabel;

    case Issued = 'issued';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case Reissued = 'reissued'; // replaced by a newer ticket (see original_ticket_id chain)
    case Void = 'void';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Issued => 'success',
            self::Cancelled, self::Void => 'danger',
            self::Refunded => 'warning',
            self::Reissued => 'gray',
        };
    }

    /** Ticket still counts toward the booking's revenue and cost. */
    public function isActive(): bool
    {
        return $this === self::Issued;
    }
}
