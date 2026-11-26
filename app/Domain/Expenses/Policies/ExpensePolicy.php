<?php

namespace App\Domain\Expenses\Policies;

use App\Domain\Expenses\Models\Expense;
use App\Models\User;

/** Edit/delete only while the expense is an editable draft; workflow actions live in ExpenseService. */
class ExpensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('expenses.view') || $user->can('expenses.create') || $user->can('expenses.approve');
    }

    public function view(User $user, Expense $expense): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('expenses.create');
    }

    public function update(User $user, Expense $expense): bool
    {
        return $expense->status->isEditable() && ($user->can('expenses.update') || $this->ownDraft($user, $expense));
    }

    public function delete(User $user, Expense $expense): bool
    {
        return $expense->number === null && ($user->can('expenses.delete') || $this->ownDraft($user, $expense));
    }

    /** Whoever recorded an expense may correct or discard it until it is approved. */
    private function ownDraft(User $user, Expense $expense): bool
    {
        return $user->can('expenses.create') && (int) $expense->created_by === (int) $user->id;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
