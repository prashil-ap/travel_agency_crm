<?php

namespace App\Domain\Expenses\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Expenses\Enums\ExpensePaymentMethod;
use App\Domain\Expenses\Enums\ExpensePaymentStatus;
use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Parties\Models\Supplier;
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

/** A business expense. Mutate only through ExpenseService. */
class Expense extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    /** Once submitted, only workflow fields may change (amounts and accounts are frozen). */
    private const WORKFLOW_FIELDS = [
        'status', 'number', 'submitted_at', 'verified_by', 'verified_at', 'rejection_reason', 'journal_entry_id',
        'payment_status', 'voided_at', 'void_reason', 'updated_at',
    ];

    protected $fillable = [
        'expense_date', 'expense_category_id', 'description', 'supplier_id', 'paid_to', 'reference', 'currency',
        'tax_rate_id', 'payment_method', 'paid_from_account_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'date', 'recurring_period' => 'date',
            'status' => ExpenseStatus::class,
            'payment_method' => ExpensePaymentMethod::class,
            'payment_status' => ExpensePaymentStatus::class,
            'exchange_rate' => 'decimal:8', 'amount' => 'decimal:3', 'tax_rate' => 'decimal:4', 'tax_amount' => 'decimal:3',
            'total' => 'decimal:3', 'total_base' => 'decimal:3', 'paid_at_entry' => 'decimal:3',
            'submitted_at' => 'datetime', 'verified_at' => 'datetime', 'voided_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return [
            'expense_category_id' => ExpenseCategory::class, 'supplier_id' => Supplier::class,
            'paid_from_account_id' => Account::class, 'tax_rate_id' => TaxRate::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Expense $e) {
            $was = ExpenseStatus::tryFrom((string) $e->getRawOriginal('status'));
            if ($was && ! $was->isEditable() && array_diff(array_keys($e->getDirty()), self::WORKFLOW_FIELDS)) {
                throw new LogicException('A submitted expense cannot be edited.');
            }
        });
        static::deleting(function (Expense $e) {
            if ($e->number !== null) {
                throw new LogicException('Submitted expenses are never deleted; void them instead.');
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function paidFrom(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'paid_from_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(ExpensePayment::class)->orderBy('payment_date');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function recurring(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class, 'recurring_expense_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function paidTotal(): string
    {
        // Use already-loaded payments (lists eager-load them) instead of one query per expense.
        $later = $this->relationLoaded('payments') ? $this->payments : $this->payments()->get(['amount']);

        return Money::round(Money::add($this->paid_at_entry, ...$later->pluck('amount')->all()), 3);
    }

    public function balanceDue(): string
    {
        return in_array($this->status, [ExpenseStatus::Void, ExpenseStatus::Rejected], true)
            ? '0.000'
            : Money::round(Money::sub($this->total, $this->paidTotal()), 3);
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Draft #'.$this->id;
    }
}
