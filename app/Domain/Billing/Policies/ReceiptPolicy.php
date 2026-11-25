<?php

namespace App\Domain\Billing\Policies;

use App\Domain\Billing\Models\Receipt;
use App\Models\User;

/** Receipts are immutable: create and view only (void is a separate, audited action). */
class ReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('receipts.view') || $user->can('receipts.create');
    }

    public function view(User $user, Receipt $receipt): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('receipts.create');
    }

    public function update(User $user, Receipt $receipt): bool
    {
        return false;
    }

    public function delete(User $user, Receipt $receipt): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
