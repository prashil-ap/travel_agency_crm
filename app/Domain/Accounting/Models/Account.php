<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Chart of accounts entry. Group accounts are headings only; postings go to non-group accounts. */
class Account extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $attributes = ['is_group' => false, 'is_system' => false, 'is_active' => true];

    protected $fillable = ['parent_id', 'code', 'name', 'type', 'subtype', 'is_group', 'is_active', 'currency', 'description'];

    protected function casts(): array
    {
        return ['type' => AccountType::class, 'is_group' => 'boolean', 'is_system' => 'boolean', 'is_active' => 'boolean'];
    }

    protected function tenantParents(): array
    {
        return ['parent_id' => self::class];
    }

    protected static function booted(): void
    {
        static::saving(function (Account $a) {
            if ($a->parent_id) {
                $parent = self::find($a->parent_id);
                if (! $parent?->is_group) {
                    throw new LogicException('The parent must be a group account.');
                }
                if ($parent->type !== $a->type) {
                    throw new LogicException('An account must have the same type as its group.');
                }
                if ($a->exists && $a->parent_id === $a->id) {
                    throw new LogicException('An account cannot be its own parent.');
                }
            }
        });

        static::updating(function (Account $a) {
            if ($a->hasPostings()) {
                if ($a->isDirty(['code', 'type'])) {
                    throw new LogicException('Code and type cannot change once the account has postings.');
                }
                if ($a->isDirty('is_group') && $a->is_group) {
                    throw new LogicException('An account with postings cannot become a group.');
                }
            }
        });

        static::deleting(function (Account $a) {
            if ($a->is_system || $a->hasPostings() || $a->children()->exists()) {
                throw new LogicException('This account is in use; deactivate it instead.');
            }
        });
    }

    public function hasPostings(): bool
    {
        return $this->exists && JournalLine::where('account_id', $this->id)->exists();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function label(): string
    {
        return "{$this->code} · {$this->name}";
    }
}
