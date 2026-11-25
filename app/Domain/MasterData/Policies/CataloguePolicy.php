<?php

namespace App\Domain\MasterData\Policies;

use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Airlines and airports.
 *  - Platform panel (no tenant context): Super Admin manages the shared catalogue.
 *  - Tenant panel: every active member can view; settings.master_data manages the tenant's own
 *    custom records only. Platform records are read-only for tenants.
 */
class CataloguePolicy
{
    private function inTenant(): bool
    {
        return app(TenantContext::class)->has();
    }

    public function viewAny(User $user): bool
    {
        return $this->inTenant()
            ? $user->canAccessTenant(app(TenantContext::class)->get())
            : $user->hasPlatformAbility('reference_data.manage');
    }

    public function view(User $user, Model $record): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->inTenant() ? $user->can('settings.master_data') : $user->hasPlatformAbility('reference_data.manage');
    }

    public function update(User $user, Model $record): bool
    {
        return $this->inTenant()
            ? ! $record->isGlobal() && $user->can('settings.master_data')
            : $record->isGlobal() && $user->hasPlatformAbility('reference_data.manage');
    }

    public function delete(User $user, Model $record): bool
    {
        return false; // deactivate instead: bookings will reference these records
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
