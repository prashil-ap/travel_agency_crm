<?php

namespace App\Domain\Expenses\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Models\RecurringExpense;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns due recurring schedules into DRAFT expenses. Never submits, approves or posts anything:
 * a person reviews each draft. Safe to run repeatedly: one expense per schedule per period
 * (unique key expenses_recurring_once) and missed periods are caught up.
 */
class RecurringExpenseGenerator
{
    public function __construct(
        private TenantContext $context,
        private ModuleAccess $modules,
        private ExpenseService $expenses,
        private AuditLogger $audit,
    ) {}

    /** @return int number of drafts created */
    public function runAll(?CarbonImmutable $today = null): int
    {
        $created = 0;
        foreach (Tenant::query()->cursor() as $tenant) {
            if ($this->modules->enabled(Module::Expenses, $tenant)) {
                $created += $this->context->run($tenant, fn () => $this->runForCurrentTenant($today));
            }
        }

        return $created;
    }

    public function runForCurrentTenant(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $created = 0;

        $due = RecurringExpense::where('is_active', true)->whereDate('next_run_date', '<=', $today)->pluck('id');
        foreach ($due as $id) {
            try {
                $created += DB::transaction(fn () => $this->generate($id, $today));
            } catch (Throwable $e) {
                report($e); // one bad schedule must not block the others
            }
        }

        return $created;
    }

    private function generate(int $id, CarbonImmutable $today): int
    {
        $schedule = RecurringExpense::lockForUpdate()->find($id);
        $created = 0;

        while ($schedule->is_active && $schedule->next_run_date && $schedule->next_run_date->lte($today)) {
            $period = $schedule->next_run_date->toDateString();
            if ($schedule->end_date && $schedule->next_run_date->gt($schedule->end_date)) {
                $schedule->is_active = false;
                break;
            }

            $exists = Expense::where('recurring_expense_id', $schedule->id)->whereDate('recurring_period', $period)->exists();
            if (! $exists) {
                auth()->onceUsingId($schedule->created_by);
                $this->expenses->saveDraft([
                    'expense_date' => $period, 'expense_category_id' => $schedule->expense_category_id,
                    'description' => $schedule->description ?: $schedule->name, 'supplier_id' => $schedule->supplier_id,
                    'paid_to' => $schedule->paid_to, 'currency' => $schedule->currency, 'amount' => $schedule->amount,
                    'tax_rate_id' => $schedule->tax_rate_id, 'payment_method' => $schedule->payment_method->value,
                    'paid_from_account_id' => $schedule->paid_from_account_id,
                    'notes' => "Generated from recurring schedule \"{$schedule->name}\" for {$period}.",
                    'recurring_expense_id' => $schedule->id, 'recurring_period' => $period,
                ], authorize: false);
                $created++;
            }

            $schedule->last_generated_for = $period;
            $schedule->next_run_date = $schedule->frequency->next($schedule->next_run_date, $schedule->day_of_month);
        }

        $schedule->save();
        if ($created) {
            $this->audit->log('recurring_expense.generated', $schedule, null, ['drafts' => $created]);
        }

        return $created;
    }
}
