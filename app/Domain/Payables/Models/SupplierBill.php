<?php

namespace App\Domain\Payables\Models;

use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Money\Money;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/** A supplier's invoice to us (credit purchase). Mutate only through PayablesService. */
class SupplierBill extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    private const MUTABLE_AFTER_POST = ['status', 'voided_at', 'void_reason', 'journal_entry_id', 'updated_at'];

    protected $fillable = ['supplier_id', 'supplier_reference', 'bill_date', 'due_date', 'currency', 'notes'];

    protected function casts(): array
    {
        return [
            'status' => BillStatus::class, 'bill_date' => 'date', 'due_date' => 'date',
            'exchange_rate' => 'decimal:8', 'subtotal' => 'decimal:3', 'tax_total' => 'decimal:3',
            'total' => 'decimal:3', 'total_base' => 'decimal:3', 'posted_at' => 'datetime', 'voided_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return ['supplier_id' => Supplier::class];
    }

    protected static function booted(): void
    {
        static::updating(function (SupplierBill $b) {
            if ($b->getRawOriginal('status') !== BillStatus::Draft->value && array_diff(array_keys($b->getDirty()), self::MUTABLE_AFTER_POST)) {
                throw new LogicException('A posted bill cannot be changed; void it instead.');
            }
        });
        static::deleting(function (SupplierBill $b) {
            if ($b->number !== null) {
                throw new LogicException('Posted bills are never deleted; void them instead.');
            }
        });
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierBillLine::class)->orderBy('line_no');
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

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function paid(): string
    {
        return Money::round(Money::add('0', ...$this->allocations->pluck('amount')->all()), 3);
    }

    public function outstanding(): string
    {
        return $this->status->isOpen() ? Money::round(Money::sub($this->total, $this->paid()), 3) : '0.000';
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Draft #'.$this->id;
    }
}
