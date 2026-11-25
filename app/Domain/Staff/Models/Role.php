<?php

namespace App\Domain\Staff\Models;

use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Tenant-owned role (spatie team = tenant). Not using BelongsToTenant because spatie's
 * permission cache loads roles outside any tenant context; tenant filtering is done by
 * spatie's team scoping and the forCurrentTenant() scope used by every screen.
 */
class Role extends SpatieRole
{
    protected $fillable = ['name', 'guard_name', 'key', 'is_system', 'description', 'tenant_id'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function scopeForCurrentTenant(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('tenant_id'), app(\App\Domain\Tenancy\TenantContext::class)->getOrFail()->getKey());
    }

    public function systemRole(): ?SystemRole
    {
        return $this->key ? SystemRole::tryFrom($this->key) : null;
    }
}
