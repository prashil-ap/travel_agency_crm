<?php

namespace App\Domain\Tenancy\Scopes;

use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Fail-closed scope: with no tenant context, querying a tenant-owned model throws
 * rather than silently returning every tenant's rows. Cross-tenant platform jobs must
 * opt out explicitly with ->withoutGlobalScope(TenantScope::class).
 */
class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = app(TenantContext::class)->id() ?? throw new TenantContextMissing;

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
