<?php

namespace App\Domain\Billing\Enums;

enum ReceiptMethod: string
{
    use \App\Support\TranslatedLabel;

    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';
    case Card = 'card';
    case Cheque = 'cheque';
    case Online = 'online';

    public function englishLabel(): string
    {
        return match ($this) {
            self::BankTransfer => 'Bank transfer',
            default => ucfirst($this->value),
        };
    }
}
