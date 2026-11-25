<?php

namespace App\Domain\Tenancy\Concerns;

use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Apply to every tenant-owned model. Guarantees:
 *  - reads are filtered to the current tenant (fail-closed),
 *  - tenant_id is set from context on create and cannot be spoofed,
 *  - tenant_id can never be changed after creation.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model) {
            $tenantId = app(TenantContext::class)->id() ?? throw new TenantContextMissing;

            if ($model->tenant_id !== null && (int) $model->tenant_id !== $tenantId) {
                throw new LogicException('Cannot create a record for a tenant other than the current tenant.');
            }

            $model->tenant_id = $tenantId;
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('tenant_id')) {
                throw new LogicException('tenant_id is immutable.');
            }
        });
    }

    public function initializeBelongsToTenant(): void
    {
        // tenant_id must never be mass-assigned from user input.
        $this->guarded = array_values(array_unique([...$this->guarded, 'tenant_id']));
        $this->fillable = array_values(array_diff($this->fillable, ['tenant_id']));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
