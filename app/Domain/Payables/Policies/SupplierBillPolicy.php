<?php

namespace App\Domain\Payables\Policies;

use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Models\SupplierBill;
use App\Models\User;

class SupplierBillPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('suppliers.bills') || $user->can('suppliers.payments') || $user->can('accounting.view');
    }

    public function view(User $user, SupplierBill $bill): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('suppliers.bills');
    }

    public function update(User $user, SupplierBill $bill): bool
    {
        return $bill->status === BillStatus::Draft && $user->can('suppliers.bills');
    }

    public function delete(User $user, SupplierBill $bill): bool
    {
        return $bill->status === BillStatus::Draft && $user->can('suppliers.bills');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
