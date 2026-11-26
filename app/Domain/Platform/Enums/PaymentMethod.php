<?php

namespace App\Domain\Platform\Enums;

enum PaymentMethod: string
{
    use \App\Support\TranslatedLabel;

    case BankTransfer = 'bank_transfer';
    case Cash = 'cash';
    case Card = 'card';
    case Cheque = 'cheque';
    case Other = 'other';

    public function englishLabel(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
