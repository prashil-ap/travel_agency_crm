<?php

namespace App\Domain\Expenses\Policies;

use App\Domain\Expenses\Models\RecurringExpense;
use App\Models\User;

class RecurringExpensePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('expenses.recurring');
    }

    public function view(User $user, RecurringExpense $schedule): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('expenses.recurring');
    }

    public function update(User $user, RecurringExpense $schedule): bool
    {
        return $user->can('expenses.recurring');
    }

    /** Schedules that produced expenses are deactivated, not deleted. */
    public function delete(User $user, RecurringExpense $schedule): bool
    {
        return $user->can('expenses.recurring') && ! $schedule->expenses()->exists();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
