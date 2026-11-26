<?php

namespace App\Domain\Expenses\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Expenses\Enums\ExpensePaymentMethod;
use App\Domain\Expenses\Enums\Frequency;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Schedule that generates DRAFT expenses (rent, salaries, internet...) for review. */
class RecurringExpense extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $attributes = ['is_active' => true, 'payment_method' => 'bank'];

    protected $fillable = [
        'name', 'expense_category_id', 'supplier_id', 'paid_to', 'description', 'currency', 'amount', 'tax_rate_id',
        'payment_method', 'paid_from_account_id', 'frequency', 'day_of_month', 'start_date', 'end_date', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'frequency' => Frequency::class, 'payment_method' => ExpensePaymentMethod::class,
            'amount' => 'decimal:3', 'start_date' => 'date', 'end_date' => 'date', 'next_run_date' => 'date',
            'last_generated_for' => 'date', 'is_active' => 'boolean', 'day_of_month' => 'integer',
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
        static::saving(function (RecurringExpense $r) {
            if ($r->end_date && $r->start_date && $r->end_date->lt($r->start_date)) {
                throw new \LogicException('The end date must be after the start date.');
            }
            // A new schedule, or a changed start before anything was generated, starts at start_date.
            if (! $r->last_generated_for && ($r->next_run_date === null || $r->isDirty('start_date'))) {
                $r->next_run_date = $r->start_date;
            }
            $r->created_by ??= auth()->id();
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

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
