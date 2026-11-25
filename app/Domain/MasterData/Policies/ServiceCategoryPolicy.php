<?php

namespace App\Domain\MasterData\Policies;

use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;

class ServiceCategoryPolicy
{
    public function viewAny(User $user): bool
    {
        $tenant = app(TenantContext::class)->get();

        return $tenant !== null && $user->canAccessTenant($tenant);
    }

    public function view(User $user, ServiceCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('settings.master_data');
    }

    public function update(User $user, ServiceCategory $category): bool
    {
        return $user->can('settings.master_data');
    }

    public function delete(User $user, ServiceCategory $category): bool
    {
        return ! $category->is_system && $user->can('settings.master_data');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
