<?php

namespace App\Domain\Billing\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Settles part of an invoice / debit note with a receipt or credit note. */
class DocumentAllocation extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    public const UPDATED_AT = null;

    protected $fillable = ['allocatable_type', 'allocatable_id', 'sales_document_id', 'amount', 'allocated_on', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:3', 'allocated_on' => 'date', 'created_at' => 'datetime'];
    }

    protected function tenantParents(): array
    {
        return ['sales_document_id' => SalesDocument::class];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Allocations cannot be changed; remove and re-allocate.'));
    }

    public function allocatable(): MorphTo
    {
        return $this->morphTo();
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }
}
