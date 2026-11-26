<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/** A financial entry awaiting accountant verification. Mutate only through PostingGateway. */
class PostingRequest extends Model
{
    use BelongsToTenant;

    public const CATEGORIES = [
        'invoice' => 'Invoice', 'debit_note' => 'Debit note', 'credit_note' => 'Credit note', 'receipt' => 'Receipt',
        'supplier_bill' => 'Supplier bill', 'supplier_payment' => 'Supplier payment', 'ticket_charge' => 'Ticket charge / refund',
        'journal' => 'Journal voucher', 'cash_receipt' => 'Cash/bank receipt', 'cash_payment' => 'Cash/bank payment',
        'contra' => 'Contra (transfer)', 'credit_override' => 'Credit limit override',
    ];

    protected function casts(): array
    {
        return [
            'voucher_type' => VoucherType::class, 'entry_date' => 'date', 'lines' => 'array', 'amount_base' => 'decimal:3',
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PostingRequest $r) {
            if ($r->getRawOriginal('status') !== 'pending') {
                throw new LogicException('A verified request cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('Verification requests are never deleted.'));
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isReviewOnly(): bool
    {
        return $this->voucher_type === null;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst(str_replace('_', ' ', $this->category));
    }
}
