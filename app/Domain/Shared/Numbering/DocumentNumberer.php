<?php

namespace App\Domain\Shared\Numbering;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Gap-free, per-tenant, concurrency-safe document numbers (CUS-00001, SUP-00001, later INV-...).
 * Row-locks the sequence, so two simultaneous requests can never receive the same number.
 * Prefix/padding are configurable per tenant (invoice numbering settings build on this).
 */
class DocumentNumberer
{
    /** Default prefixes; tenants may override in number_sequences. */
    public const DEFAULTS = [
        'customer' => 'CUS-',
        'supplier' => 'SUP-',
        'booking' => 'BK-',
        'hotel' => 'HTL-',
        'visa' => 'VIS-',
        'tour' => 'TUR-',
        'holiday' => 'HOL-',
        'insurance' => 'INS-',
        'transfer' => 'TRF-',
        'quotation' => 'QUO-',
        'invoice' => 'INV-',
        'credit_note' => 'CN-',
        'debit_note' => 'DN-',
        'receipt' => 'RCT-',
        'expense' => 'EXP-',
        'supplier_bill' => 'BILL-',
        'supplier_payment' => 'SPAY-',
        // Accounting vouchers (one series per voucher type)
        'jv_sales' => 'SV-', 'jv_purchase' => 'PV-', 'jv_payment' => 'PAY-', 'jv_receipt' => 'RV-',
        'jv_contra' => 'CV-', 'jv_journal' => 'JV-', 'jv_expense' => 'EV-', 'jv_credit_note' => 'CNV-',
        'jv_debit_note' => 'DNV-', 'jv_reversal' => 'REV-', 'jv_opening' => 'OB-', 'jv_closing' => 'YC-',
    ];

    public function next(string $key): string
    {
        return DB::transaction(function () use ($key) {
            $sequence = $this->lockedSequence($key);
            $number = $sequence->next_number;
            $sequence->increment('next_number');

            return $sequence->prefix.str_pad((string) $number, $sequence->padding, '0', STR_PAD_LEFT);
        });
    }

    /**
     * Change a sequence's format. The next number may only move forward, so a number already
     * issued can never be handed out again (and unique indexes stay safe).
     *
     * @return array{prefix:string, padding:int, next_number:int}
     */
    public function configure(string $key, string $prefix, int $padding, int $nextNumber): array
    {
        if (! preg_match('/^[A-Za-z0-9\-\/_]{0,15}$/', $prefix)) {
            throw new \InvalidArgumentException('Prefix may contain letters, digits, - / _ (max 15).');
        }
        if ($padding < 1 || $padding > 10) {
            throw new \InvalidArgumentException('Padding must be between 1 and 10 digits.');
        }

        return DB::transaction(function () use ($key, $prefix, $padding, $nextNumber) {
            $seq = $this->lockedSequence($key);
            if ($nextNumber < $seq->next_number) {
                throw new \InvalidArgumentException("The next {$key} number cannot be lower than {$seq->next_number}.");
            }
            $seq->update(['prefix' => strtoupper($prefix), 'padding' => $padding, 'next_number' => $nextNumber]);

            return $seq->only(['prefix', 'padding', 'next_number']);
        });
    }

    /** Current setting without consuming a number. */
    public function current(string $key): array
    {
        return DB::transaction(fn () => $this->lockedSequence($key)->only(['prefix', 'padding', 'next_number']));
    }

    private function lockedSequence(string $key): NumberSequence
    {
        $sequence = NumberSequence::where('key', $key)->lockForUpdate()->first();
        if ($sequence) {
            return $sequence;
        }

        try {
            NumberSequence::create(['key' => $key, 'prefix' => self::DEFAULTS[$key] ?? strtoupper($key).'-', 'padding' => 5, 'next_number' => 1]);
        } catch (QueryException $e) {
            // Another request created it first; fall through and lock it.
        }

        return NumberSequence::where('key', $key)->lockForUpdate()->firstOrFail();
    }
}
