<?php

namespace App\Domain\Expenses\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** A later payment against an approved credit/partly-paid expense. Immutable. */
class ExpensePayment extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['expense_id', 'payment_date', 'account_id', 'amount', 'reference', 'journal_entry_id', 'created_by'];

    protected function casts(): array
    {
        return ['payment_date' => 'date', 'amount' => 'decimal:3'];
    }

    protected function tenantParents(): array
    {
        return ['expense_id' => Expense::class, 'account_id' => Account::class];
    }

    protected static function booted(): void
    {
        static::updating(function (ExpensePayment $p) {
            if (array_diff(array_keys($p->getDirty()), ['journal_entry_id', 'updated_at'])) {
                throw new LogicException('Expense payments cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('Expense payments cannot be deleted.'));
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
