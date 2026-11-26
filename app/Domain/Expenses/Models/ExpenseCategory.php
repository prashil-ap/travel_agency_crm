<?php

namespace App\Domain\Expenses\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Expense category (group or postable). Each postable category maps to a ledger account. */
class ExpenseCategory extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $attributes = ['is_group' => false, 'is_system' => false, 'is_active' => true, 'sort_order' => 0];

    protected $fillable = ['parent_id', 'code', 'name', 'account_id', 'is_group', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['is_group' => 'boolean', 'is_system' => 'boolean', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    protected function tenantParents(): array
    {
        return ['parent_id' => self::class, 'account_id' => Account::class];
    }

    protected static function booted(): void
    {
        static::saving(function (ExpenseCategory $c) {
            if ($c->parent_id && ! self::whereKey($c->parent_id)->where('is_group', true)->exists()) {
                throw new LogicException('The parent must be a category group.');
            }
        });
        static::deleting(function (ExpenseCategory $c) {
            if ($c->is_system || $c->children()->exists() || Expense::where('expense_category_id', $c->id)->exists()) {
                throw new LogicException('This category is in use; deactivate it instead.');
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** "Office expenses › Rent" */
    public function fullName(): string
    {
        return $this->parent_id ? $this->parent?->name.' › '.$this->name : $this->name;
    }

    /** Postable categories as select options grouped by parent. */
    public static function options(): array
    {
        return self::with('parent')->where('is_group', false)->where('is_active', true)->orderBy('sort_order')->get()
            ->groupBy(fn ($c) => $c->parent?->name ?? 'Other')
            ->map(fn ($g) => $g->mapWithKeys(fn ($c) => [$c->id => $c->name])->all())->all();
    }
}
