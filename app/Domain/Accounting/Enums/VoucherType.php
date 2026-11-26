<?php

namespace App\Domain\Accounting\Enums;

enum VoucherType: string
{
    use \App\Support\TranslatedLabel;

    case Sales = 'sales';
    case Purchase = 'purchase';
    case Payment = 'payment';
    case Receipt = 'receipt';
    case Contra = 'contra';
    case Journal = 'journal';
    case Expense = 'expense';
    case CreditNote = 'credit_note';
    case DebitNote = 'debit_note';
    case Reversal = 'reversal';
    case Opening = 'opening';
    case Closing = 'closing';

    public function englishLabel(): string
    {
        return match ($this) {
            self::CreditNote => 'Credit note',
            self::DebitNote => 'Debit note',
            self::Opening => 'Opening balance',
            self::Closing => 'Year-end closing',
            default => ucfirst($this->value),
        };
    }

    /** Number prefix per voucher type (sequence key "jv_{value}"). */
    public function prefix(): string
    {
        return match ($this) {
            self::Sales => 'SV-', self::Purchase => 'PV-', self::Payment => 'PAY-', self::Receipt => 'RV-',
            self::Contra => 'CV-', self::Journal => 'JV-', self::Expense => 'EV-', self::CreditNote => 'CNV-',
            self::DebitNote => 'DNV-', self::Reversal => 'REV-', self::Opening => 'OB-', self::Closing => 'YC-',
        };
    }
}
