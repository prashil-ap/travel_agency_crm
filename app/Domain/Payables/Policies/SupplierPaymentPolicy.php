<?php

namespace App\Domain\Payables\Policies;

use App\Domain\Payables\Models\SupplierPayment;
use App\Models\User;

/** Payments are immutable: create and view only (void is a separate, audited action). */
class SupplierPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('suppliers.payments') || $user->can('accounting.view');
    }

    public function view(User $user, SupplierPayment $payment): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('suppliers.payments');
    }

    public function update(User $user, SupplierPayment $payment): bool
    {
        return false;
    }

    public function delete(User $user, SupplierPayment $payment): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
