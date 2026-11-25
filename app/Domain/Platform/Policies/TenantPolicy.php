<?php

namespace App\Domain\Platform\Policies;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

/** Platform-side administration of tenant accounts (not tenant business data). */
class TenantPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformAbility('tenants.view');
    }

    public function view(User $user, Tenant $tenant): bool
    {
        return $user->hasPlatformAbility('tenants.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformAbility('tenants.manage');
    }

    public function update(User $user, Tenant $tenant): bool
    {
        return $user->hasPlatformAbility('tenants.manage');
    }

    public function suspend(User $user, Tenant $tenant): bool
    {
        return $user->hasPlatformAbility('tenants.manage');
    }

    public function manageSubscription(User $user, Tenant $tenant): bool
    {
        return $user->hasPlatformAbility('subscriptions.manage');
    }

    public function recordPayment(User $user, Tenant $tenant): bool
    {
        return $user->hasPlatformAbility('payments.record');
    }

    /** Tenants are never hard-deleted from the platform UI (financial history). */
    public function delete(User $user, Tenant $tenant): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
