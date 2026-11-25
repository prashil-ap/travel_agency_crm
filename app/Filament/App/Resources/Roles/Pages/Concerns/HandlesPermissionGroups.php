<?php

namespace App\Filament\App\Resources\Roles\Pages\Concerns;

use App\Domain\Staff\Models\Role;
use App\Domain\Staff\PermissionRegistry;
use App\Filament\App\Resources\Roles\RoleResource;
use Illuminate\Support\Str;

trait HandlesPermissionGroups
{
    /** Flatten grouped checkbox state into a permission list. */
    protected function collectPermissions(array $data): array
    {
        return array_values(array_unique(array_merge(...array_values(array_map(
            fn ($v) => (array) $v, $data['permission_groups'] ?? [],
        )))));
    }

    /**
     * Permissions of currently disabled modules are not shown in the editor; keep them so that
     * saving the form never silently strips them (they come back when the module is re-enabled).
     */
    protected function hiddenPermissions(?Role $role): array
    {
        if (! $role) {
            return [];
        }
        $visible = array_merge(...array_values(array_map('array_keys', RoleResource::permissionGroups())) ?: [[]]);

        return array_values(array_diff($role->permissions()->pluck('name')->all(), $visible));
    }

    protected function groupedState(Role $role): array
    {
        $granted = $role->permissions()->pluck('name')->all();
        $state = [];
        foreach (RoleResource::permissionGroups() as $group => $options) {
            $state[Str::slug($group, '_')] = array_values(array_intersect(array_keys($options), $granted));
        }

        return $state;
    }
}
