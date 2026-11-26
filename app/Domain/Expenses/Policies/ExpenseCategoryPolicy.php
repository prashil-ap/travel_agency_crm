<?php

namespace App\Domain\Expenses\Policies;

use App\Domain\Expenses\Models\ExpenseCategory;
use App\Models\User;

class ExpenseCategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('settings.master_data') || $user->can('expenses.view');
    }

    public function view(User $user, ExpenseCategory $category): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('settings.master_data');
    }

    public function update(User $user, ExpenseCategory $category): bool
    {
        return $user->can('settings.master_data');
    }

    public function delete(User $user, ExpenseCategory $category): bool
    {
        return ! $category->is_system && $user->can('settings.master_data');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
