<?php

namespace App\Domain\Expenses\Enums;

enum ExpensePaymentMethod: string
{
    use \App\Support\TranslatedLabel;

    case Cash = 'cash';
    case Bank = 'bank';
    case Card = 'card';
    case Credit = 'credit';
    case Partial = 'partial';

    public function englishLabel(): string
    {
        return match ($this) {
            self::Bank => 'Bank transfer',
            self::Credit => 'On credit (pay later)',
            self::Partial => 'Partly paid now',
            default => ucfirst($this->value),
        };
    }

    /** Needs a cash/bank account to pay from when recorded. */
    public function paysNow(): bool
    {
        return $this !== self::Credit;
    }
}
