<?php

namespace App\Domain\Payables\Enums;

enum BillStatus: string
{
    use \App\Support\TranslatedLabel;

    case Draft = 'draft';
    case Posted = 'posted';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Void = 'void';

    public function englishLabel(): string
    {
        return match ($this) {
            self::PartiallyPaid => 'Partially paid',
            self::Posted => 'Unpaid',
            default => ucfirst($this->value),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Posted => 'danger',
            self::PartiallyPaid => 'warning',
            self::Paid => 'success',
            self::Void => 'gray',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Posted, self::PartiallyPaid], true);
    }
}
