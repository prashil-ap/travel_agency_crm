<?php

namespace App\Domain\Billing\Policies;

use App\Domain\Billing\Models\TaxRate;
use App\Models\User;

class TaxRatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function view(User $user, TaxRate $rate): bool
    {
        return $user->can('settings.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('settings.manage');
    }

    /** Rates are snapshotted on lines, so editing never changes issued documents. */
    public function update(User $user, TaxRate $rate): bool
    {
        return $user->can('settings.manage');
    }

    public function delete(User $user, TaxRate $rate): bool
    {
        return false; // deactivate instead
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
