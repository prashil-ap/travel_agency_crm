<?php

namespace App\Domain\Platform\Policies;

use App\Domain\Platform\Models\PlatformAuditLog;
use App\Models\User;

class PlatformAuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformAbility('audit.view');
    }

    public function view(User $user, PlatformAuditLog $log): bool
    {
        return $user->hasPlatformAbility('audit.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, PlatformAuditLog $log): bool
    {
        return false;
    }

    public function delete(User $user, PlatformAuditLog $log): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
