<?php

namespace App\Domain\Platform\Policies;

use App\Domain\Platform\Models\Plan;
use App\Models\User;

class PlanPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPlatformAbility('plans.view');
    }

    public function view(User $user, Plan $plan): bool
    {
        return $user->hasPlatformAbility('plans.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPlatformAbility('plans.manage');
    }

    public function update(User $user, Plan $plan): bool
    {
        return $user->hasPlatformAbility('plans.manage');
    }

    /** Plans with subscription history are deactivated, never deleted. */
    public function delete(User $user, Plan $plan): bool
    {
        return $user->hasPlatformAbility('plans.manage') && ! $plan->subscriptions()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
