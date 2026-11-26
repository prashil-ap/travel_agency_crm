<?php

namespace App\Domain\Billing\Enums;

enum DocumentType: string
{
    use \App\Support\TranslatedLabel;

    case Quotation = 'quotation';
    case Invoice = 'invoice';
    case CreditNote = 'credit_note';
    case DebitNote = 'debit_note';

    public function englishLabel(): string
    {
        return match ($this) {
            self::Quotation => 'Quotation',
            self::Invoice => 'Tax invoice',
            self::CreditNote => 'Credit note',
            self::DebitNote => 'Debit note',
        };
    }

    /** Number sequence key (prefix configurable per tenant). */
    public function sequenceKey(): string
    {
        return $this->value;
    }

    public function defaultPrefix(): string
    {
        return match ($this) {
            self::Quotation => 'QUO-',
            self::Invoice => 'INV-',
            self::CreditNote => 'CN-',
            self::DebitNote => 'DN-',
        };
    }

    /** Documents that create a receivable the customer must pay. */
    public function isReceivable(): bool
    {
        return in_array($this, [self::Invoice, self::DebitNote], true);
    }
}
