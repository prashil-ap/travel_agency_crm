<?php

namespace App\Domain\Staff;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Spatie\Permission\Contracts\PermissionsTeamResolver;

/**
 * Spatie "teams" = our tenants. The team is always the current TenantContext, so roles and
 * permission checks can never be evaluated against another tenant.
 */
class TenantTeamResolver implements PermissionsTeamResolver
{
    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        $id = $id instanceof Model ? $id->getKey() : $id;

        if ($id !== null && (int) $id !== app(TenantContext::class)->id()) {
            throw new LogicException('Permission team must match the current tenant context; use TenantContext instead.');
        }
    }

    public function getPermissionsTeamId(): int|string|null
    {
        return app(TenantContext::class)->id();
    }
}
