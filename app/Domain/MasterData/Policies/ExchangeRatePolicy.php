<?php

namespace App\Domain\MasterData\Policies;

use App\Domain\MasterData\Models\ExchangeRate;
use App\Models\User;

class ExchangeRatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('settings.exchange_rates') || $user->can('accounting.view') || $user->can('invoices.view');
    }

    public function view(User $user, ExchangeRate $rate): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('settings.exchange_rates');
    }

    public function update(User $user, ExchangeRate $rate): bool
    {
        return $user->can('settings.exchange_rates');
    }

    public function delete(User $user, ExchangeRate $rate): bool
    {
        return false; // transactions keep the rate they used; history stays
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
