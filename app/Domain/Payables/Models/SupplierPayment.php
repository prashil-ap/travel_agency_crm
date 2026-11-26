<?php

namespace App\Domain\Payables\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Money\Money;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Money paid to a supplier. Immutable except voiding; unallocated value is an advance. */
class SupplierPayment extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['supplier_id', 'payment_date', 'account_id', 'currency', 'amount', 'reference', 'notes'];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date', 'exchange_rate' => 'decimal:8', 'amount' => 'decimal:3', 'amount_base' => 'decimal:3',
            'voided_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return ['supplier_id' => Supplier::class, 'account_id' => Account::class];
    }

    protected static function booted(): void
    {
        static::updating(function (SupplierPayment $p) {
            if (array_diff(array_keys($p->getDirty()), ['status', 'voided_at', 'void_reason', 'journal_entry_id', 'updated_at'])) {
                throw new LogicException('Supplier payments cannot be changed; void them instead.');
            }
        });
        static::deleting(fn () => throw new LogicException('Supplier payments are never deleted; void them instead.'));
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isVoid(): bool
    {
        return $this->status === 'void';
    }

    public function unallocated(): string
    {
        return $this->isVoid() ? '0.000' : Money::round(Money::sub($this->amount, Money::add('0', ...$this->allocations->pluck('amount')->all())), 3);
    }
}
