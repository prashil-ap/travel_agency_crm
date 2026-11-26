<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\ReceiptMethod;
use App\Domain\Parties\Models\Customer;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Money\Money;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/** Money received from a customer. Immutable after creation except voiding (if unposted). */
class Receipt extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['customer_id', 'receipt_date', 'currency', 'amount', 'method', 'reference', 'notes'];

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'method' => ReceiptMethod::class,
            'exchange_rate' => 'decimal:8',
            'amount' => 'decimal:3',
            'amount_base' => 'decimal:3',
            'voided_at' => 'datetime',
            'financially_posted_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return ['customer_id' => Customer::class];
    }

    protected static function booted(): void
    {
        static::updating(function (Receipt $r) {
            if (array_diff(array_keys($r->getDirty()), ['status', 'voided_at', 'voided_by', 'void_reason', 'financially_posted_at', 'journal_entry_id', 'updated_at'])) {
                throw new LogicException('Receipts cannot be changed; void and re-enter instead.');
            }
        });
        static::deleting(fn () => throw new LogicException('Receipts are never deleted; void them instead.'));
    }

    public function isVoid(): bool
    {
        return $this->status === 'void';
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function allocations(): MorphMany
    {
        return $this->morphMany(DocumentAllocation::class, 'allocatable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** Adds `allocated_total` in the same query, so unallocated() needs no per-row lookup. */
    public function scopeWithAllocationTotals(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('receipts.*');
        }

        return $query->selectSub(DocumentAllocation::query()->withoutGlobalScopes()->selectRaw('COALESCE(SUM(amount), 0)')
            ->where('allocatable_type', $this->getMorphClass())->whereColumn('document_allocations.allocatable_id', 'receipts.id'), 'allocated_total');
    }

    /** Received but not yet allocated to any invoice (customer advance). */
    public function unallocated(): string
    {
        if ($this->isVoid()) {
            return '0.000';
        }
        $allocated = match (true) {
            array_key_exists('allocated_total', $this->attributes) => (string) $this->attributes['allocated_total'],
            $this->relationLoaded('allocations') => Money::add('0', ...$this->allocations->pluck('amount')->all()),
            default => Money::add('0', ...$this->allocations()->pluck('amount')->all()),
        };

        return Money::round(Money::sub($this->amount, $allocated), 3);
    }
    public function journalEntry(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Domain\Accounting\Models\JournalEntry::class);
    }
}
