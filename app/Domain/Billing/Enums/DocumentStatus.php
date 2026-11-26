<?php

namespace App\Domain\Billing\Enums;

enum DocumentStatus: string
{
    use \App\Support\TranslatedLabel;

    case Draft = 'draft';
    case Sent = 'sent';             // quotation shared with customer
    case Accepted = 'accepted';     // quotation
    case Declined = 'declined';     // quotation
    case Converted = 'converted';   // quotation turned into an invoice
    case Issued = 'issued';         // invoice / note: final, numbered, immutable
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';             // invoice / debit note fully settled; credit note fully applied
    case Void = 'void';

    public function englishLabel(): string
    {
        return match ($this) {
            self::PartiallyPaid => 'Partially paid',
            default => ucfirst($this->value),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Sent, self::Issued => 'info',
            self::Accepted, self::Converted, self::Paid => 'success',
            self::PartiallyPaid => 'warning',
            self::Declined, self::Void => 'danger',
        };
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Issued, self::PartiallyPaid, self::Paid], true);
    }
}
