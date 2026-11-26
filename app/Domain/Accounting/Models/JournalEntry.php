<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Posted voucher. Immutable: the only change ever allowed is linking the reversal that cancels it.
 * Create exclusively via PostingService.
 */
class JournalEntry extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['entry_date' => 'date', 'voucher_type' => VoucherType::class, 'total' => 'decimal:3', 'posted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (JournalEntry $e) {
            $dirty = array_keys($e->getDirty());
            $allowed = $e->getOriginal('reversed_by_id') === null ? ['reversed_by_id', 'updated_at'] : [];
            if (array_diff($dirty, $allowed)) {
                throw new LogicException('Posted journal entries cannot be changed; post a reversal instead.');
            }
        });
        static::deleting(fn () => throw new LogicException('Posted journal entries cannot be deleted; post a reversal instead.'));
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_id');
    }

    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function isReversed(): bool
    {
        return $this->reversed_by_id !== null;
    }
}
