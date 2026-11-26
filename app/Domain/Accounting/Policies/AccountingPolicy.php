<?php

namespace App\Domain\Accounting\Policies;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountingPeriod;
use App\Domain\Accounting\Models\FiscalYear;
use App\Domain\Accounting\Models\JournalEntry;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Accounts: view = accounting.view, manage = accounting.chart.
 * Journal entries: view only (posting goes through services, never through CRUD).
 * Fiscal years / periods: view = accounting.view, manage = accounting.periods.
 */
class AccountingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('accounting.view');
    }

    public function view(User $user, Model $model): bool
    {
        return $user->can('accounting.view');
    }

    public function create(User $user): bool
    {
        return $user->can('accounting.chart') || $user->can('accounting.periods');
    }

    public function update(User $user, Model $model): bool
    {
        return match (true) {
            $model instanceof Account => $user->can('accounting.chart'),
            $model instanceof FiscalYear, $model instanceof AccountingPeriod => $user->can('accounting.periods'),
            default => false,
        };
    }

    public function delete(User $user, Model $model): bool
    {
        return $model instanceof Account && $user->can('accounting.chart') && ! $model->is_system && ! $model->hasPostings();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
