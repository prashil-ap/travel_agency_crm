<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/** Immutable debit/credit line (base currency). */
class JournalLine extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'debit' => 'decimal:3', 'credit' => 'decimal:3', 'foreign_amount' => 'decimal:3',
            'exchange_rate' => 'decimal:8', 'entry_date' => 'date', 'line_no' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Journal lines cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Journal lines cannot be deleted.'));
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function party(): MorphTo
    {
        return $this->morphTo();
    }
}
