<?php

namespace App\Domain\Accounting\Enums;

enum AccountType: string
{
    use \App\Support\TranslatedLabel;

    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Income = 'income';
    case Expense = 'expense';

    public function englishLabel(): string
    {
        return ucfirst($this->value);
    }

    /** Assets and expenses increase with debits; liabilities, equity and income with credits. */
    public function isDebitNormal(): bool
    {
        return in_array($this, [self::Asset, self::Expense], true);
    }

    /** Income statement accounts are closed to retained earnings at year end. */
    public function isProfitAndLoss(): bool
    {
        return in_array($this, [self::Income, self::Expense], true);
    }
}
