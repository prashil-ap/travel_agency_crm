<?php

namespace App\Domain\MasterData\Concerns;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Reference data shared by all tenants (tenant_id NULL, managed by the platform) plus custom
 * records a tenant adds for itself (tenant_id = tenant).
 *  - In a tenant context: sees platform records + its own custom records only.
 *  - Without a tenant context (platform admin, seeders): sees platform records only.
 *  - Tenants can never modify or delete platform records, and tenant_id is immutable.
 */
trait SharedCatalogue
{
    public static function bootSharedCatalogue(): void
    {
        static::addGlobalScope('catalogue', function (Builder $query) {
            $tenantId = app(TenantContext::class)->id();
            $column = $query->getModel()->qualifyColumn('tenant_id');

            $tenantId
                ? $query->where(fn (Builder $q) => $q->whereNull($column)->orWhere($column, $tenantId))
                : $query->whereNull($column);
        });

        static::creating(function (Model $model) {
            $model->tenant_id = app(TenantContext::class)->id(); // never trust a supplied value
        });

        static::updating(function (Model $model) {
            if ($model->isDirty('tenant_id')) {
                throw new LogicException('tenant_id is immutable.');
            }
            static::assertEditableInContext($model);
        });

        static::deleting(fn (Model $model) => static::assertEditableInContext($model));
    }

    public function initializeSharedCatalogue(): void
    {
        $this->guarded = array_values(array_unique([...$this->guarded, 'tenant_id']));
        $this->fillable = array_values(array_diff($this->fillable, ['tenant_id']));
    }

    public function isGlobal(): bool
    {
        return $this->tenant_id === null;
    }

    private static function assertEditableInContext(Model $model): void
    {
        $tenantId = app(TenantContext::class)->id();

        if ($tenantId !== null && (int) $model->getOriginal('tenant_id') !== $tenantId) {
            throw new LogicException('Platform reference records cannot be changed by a tenant.');
        }
        if ($tenantId === null && $model->getOriginal('tenant_id') !== null) {
            throw new LogicException('Tenant custom records can only be changed by that tenant.');
        }
    }
}
