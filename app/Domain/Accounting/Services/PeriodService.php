<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\AccountingPeriod;
use App\Domain\Accounting\Models\FiscalYear;
use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Fiscal years and monthly periods; locking controls which dates accept postings. */
class PeriodService
{
    public function __construct(private TenantContext $context, private AuditLogger $audit) {}

    /** First month of the fiscal year for the tenant (1 = January, the Oman default). */
    public function startMonth(?Tenant $tenant = null): int
    {
        $tenant ??= $this->context->getOrFail();

        return max(1, min(12, (int) ($tenant->settings['accounting']['fiscal_year_start_month'] ?? 1)));
    }

    /** Create the fiscal year containing $date (with 12 monthly periods) if it does not exist. */
    public function ensureYearFor(CarbonInterface|string $date, ?Tenant $tenant = null): FiscalYear
    {
        $date = Carbon::parse($date);
        $existing = FiscalYear::whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->first();
        if ($existing) {
            return $existing;
        }

        $month = $this->startMonth($tenant);
        $start = Carbon::create($date->month >= $month ? $date->year : $date->year - 1, $month, 1)->startOfDay();

        return $this->createYear($start);
    }

    public function createYear(CarbonInterface $start): FiscalYear
    {
        $start = Carbon::parse($start)->startOfMonth();
        $end = $start->copy()->addYear()->subDay();

        return DB::transaction(function () use ($start, $end) {
            $overlap = FiscalYear::whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->exists();
            if ($overlap) {
                throw new PostingRejected('This fiscal year overlaps an existing one.');
            }

            $name = $start->month === 1 ? (string) $start->year : "{$start->year}-".($start->year + 1);
            $year = FiscalYear::create(['name' => "FY {$name}", 'start_date' => $start->toDateString(), 'end_date' => $end->toDateString()]);

            for ($m = 0; $m < 12; $m++) {
                $pStart = $start->copy()->addMonthsNoOverflow($m);
                $year->periods()->create([
                    'name' => $pStart->format('M Y'),
                    'start_date' => $pStart->toDateString(),
                    'end_date' => $pStart->copy()->endOfMonth()->toDateString(),
                ]);
            }

            return $year;
        });
    }

    /** The open period that a posting dated $date belongs to. */
    public function openPeriodFor(CarbonInterface|string $date): AccountingPeriod
    {
        $date = Carbon::parse($date)->toDateString();
        $period = AccountingPeriod::whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->first();

        if (! $period) {
            throw new PostingRejected("No accounting period exists for {$date}. Create the fiscal year first.");
        }
        if (! $period->isOpen()) {
            throw new PostingRejected("The period {$period->name} is {$period->status}; no postings are allowed for {$date}.");
        }

        return $period;
    }

    public function lock(AccountingPeriod $period): AccountingPeriod
    {
        $this->authorize();
        if ($period->status !== 'open') {
            throw new PostingRejected("{$period->name} is already {$period->status}.");
        }
        $period->forceFill(['status' => 'locked', 'locked_at' => now(), 'locked_by' => auth()->id()])->save();
        $this->audit->log('accounting.period_locked', $period, ['status' => 'open'], ['status' => 'locked']);

        return $period;
    }

    public function unlock(AccountingPeriod $period, string $reason): AccountingPeriod
    {
        $this->authorize();
        if ($period->status !== 'locked') {
            throw new PostingRejected('Only locked periods can be reopened (closed years stay closed).');
        }
        if (trim($reason) === '') {
            throw new PostingRejected('A reason is required to reopen a period.');
        }
        $period->forceFill(['status' => 'open', 'locked_at' => null, 'locked_by' => null])->save();
        $this->audit->log('accounting.period_unlocked', $period, ['status' => 'locked'], ['status' => 'open'], ['reason' => $reason]);

        return $period;
    }

    private function authorize(): void
    {
        if (! auth()->user()?->can('accounting.periods')) {
            throw new AuthorizationException('You are not allowed to manage accounting periods.');
        }
    }
}
