<?php

namespace App\Domain\Staff\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Base policy mapping standard abilities to catalogue permissions ("{prefix}.view" etc.).
 * Tenant isolation is already enforced by BelongsToTenant; this adds the level-3 check, which
 * itself includes membership and module entitlement (TenantPermissions).
 */
abstract class PermissionPolicy
{
    abstract protected function prefix(): string;

    public function viewAny(User $user): bool
    {
        return $user->can($this->prefix().'.view');
    }

    public function view(User $user, Model $model): bool
    {
        return $user->can($this->prefix().'.view');
    }

    public function create(User $user): bool
    {
        return $user->can($this->prefix().'.create');
    }

    public function update(User $user, Model $model): bool
    {
        return $user->can($this->prefix().'.update');
    }

    public function delete(User $user, Model $model): bool
    {
        return $user->can($this->prefix().'.delete');
    }

    public function restore(User $user, Model $model): bool
    {
        return $user->can($this->prefix().'.delete');
    }

    public function forceDelete(User $user, Model $model): bool
    {
        return false; // history is never hard-deleted from the UI
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }

    public function restoreAny(User $user): bool
    {
        return false;
    }

    public function export(User $user): bool
    {
        return $user->can($this->prefix().'.export');
    }
}
