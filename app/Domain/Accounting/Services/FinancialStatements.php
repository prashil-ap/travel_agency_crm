<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Financial statements built only from posted journal lines (base currency).
 *
 * Profit & Loss excludes year-end closing vouchers, so a closed year still shows its result.
 * The Balance Sheet uses every line up to the date; income and expense accounts that have not
 * been closed yet appear as "Current period earnings" under equity, so assets = liabilities + equity.
 */
class FinancialStatements
{
    /**
     * @return array{from:string, to:string, income:list<array>, cost_of_sales:list<array>, expenses:list<array>,
     *   total_income:string, total_cost_of_sales:string, gross_profit:string, total_expenses:string, net_profit:string}
     */
    public function profitAndLoss(string $from, string $to): array
    {
        $sums = $this->sums($from, $to, excludeClosing: true);
        $income = $cos = $expenses = [];
        foreach ($this->accounts([AccountType::Income, AccountType::Expense]) as $a) {
            [$d, $c] = $sums[$a->id] ?? ['0', '0'];
            if ($a->type === AccountType::Income) {
                $amount = Money::round(Money::sub($c, $d), 3);
                $bucket = &$income;
            } else {
                $amount = Money::round(Money::sub($d, $c), 3);
                if ($a->subtype === 'cost_of_sales') {
                    $bucket = &$cos;
                } else {
                    $bucket = &$expenses;
                }
            }
            if (Money::compare($amount, '0') !== 0) {
                $bucket[] = ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'amount' => $amount];
            }
            unset($bucket);
        }

        $ti = $this->total($income);
        $tc = $this->total($cos);
        $te = $this->total($expenses);
        $gross = Money::round(Money::sub($ti, $tc), 3);

        return [
            'from' => $from, 'to' => $to, 'income' => $income, 'cost_of_sales' => $cos, 'expenses' => $expenses,
            'total_income' => $ti, 'total_cost_of_sales' => $tc, 'gross_profit' => $gross,
            'total_expenses' => $te, 'net_profit' => Money::round(Money::sub($gross, $te), 3),
        ];
    }

    /**
     * @return array{as_at:string, assets:list<array>, liabilities:list<array>, equity:list<array>, current_earnings:string,
     *   total_assets:string, total_liabilities:string, total_equity:string, balanced:bool, difference:string}
     */
    public function balanceSheet(string $asAt): array
    {
        $sums = $this->sums(null, $asAt);
        $sections = ['asset' => [], 'liability' => [], 'equity' => []];
        $earnings = '0';
        foreach ($this->accounts(AccountType::cases()) as $a) {
            [$d, $c] = $sums[$a->id] ?? ['0', '0'];
            switch ($a->type) {
                case AccountType::Income:
                    $earnings = Money::add($earnings, Money::sub($c, $d));
                    break;
                case AccountType::Expense:
                    $earnings = Money::sub($earnings, Money::sub($d, $c));
                    break;
                default:
                    $amount = Money::round($a->type === AccountType::Asset ? Money::sub($d, $c) : Money::sub($c, $d), 3);
                    if (Money::compare($amount, '0') !== 0) {
                        $sections[$a->type->value][] = ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'amount' => $amount];
                    }
            }
        }
        $earnings = Money::round($earnings, 3);
        $ta = $this->total($sections['asset']);
        $tl = $this->total($sections['liability']);
        $teq = Money::round(Money::add($this->total($sections['equity']), $earnings), 3);
        $diff = Money::round(Money::sub($ta, Money::add($tl, $teq)), 3);

        return [
            'as_at' => $asAt, 'assets' => $sections['asset'], 'liabilities' => $sections['liability'], 'equity' => $sections['equity'],
            'current_earnings' => $earnings, 'total_assets' => $ta, 'total_liabilities' => $tl, 'total_equity' => $teq,
            'balanced' => Money::compare($diff, '0') === 0, 'difference' => $diff,
        ];
    }

    /**
     * Daily income & expense: P&L for one day plus cash and bank movement.
     *
     * @return array{date:string, pnl:array, cash:list<array>, cash_in:string, cash_out:string}
     */
    public function daily(string $date): array
    {
        $pnl = $this->profitAndLoss($date, $date);
        $cash = [];
        $in = $out = '0';
        $sums = $this->sums($date, $date);
        $opening = $this->sums(null, CarbonImmutable::parse($date)->subDay()->toDateString());
        foreach (Account::whereIn('subtype', ['cash', 'bank'])->where('is_group', false)->orderBy('code')->get() as $a) {
            [$d, $c] = $sums[$a->id] ?? ['0', '0'];
            [$od, $oc] = $opening[$a->id] ?? ['0', '0'];
            $open = Money::sub($od, $oc);
            if (Money::compare($d, '0') === 0 && Money::compare($c, '0') === 0 && Money::compare($open, '0') === 0) {
                continue;
            }
            $in = Money::add($in, $d);
            $out = Money::add($out, $c);
            $cash[] = ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'opening' => Money::round($open, 3),
                'in' => Money::round($d, 3), 'out' => Money::round($c, 3), 'closing' => Money::round(Money::add($open, Money::sub($d, $c)), 3)];
        }

        return ['date' => $date, 'pnl' => $pnl, 'cash' => $cash, 'cash_in' => Money::round($in, 3), 'cash_out' => Money::round($out, 3)];
    }

    /**
     * Month-by-month income, cost of sales, expenses and profit for a year (Jan–Dec of $year,
     * or the 12 months starting at $startMonth).
     *
     * @return array{months:list<array{label:string, from:string, to:string, income:string, cost_of_sales:string, expenses:string, profit:string}>, totals:array}
     */
    public function monthly(int $year, int $startMonth = 1): array
    {
        $start = CarbonImmutable::create($year, $startMonth, 1);
        $months = [];
        $tot = ['income' => '0', 'cost_of_sales' => '0', 'expenses' => '0', 'profit' => '0'];
        for ($i = 0; $i < 12; $i++) {
            $from = $start->addMonths($i);
            $to = $from->endOfMonth();
            $p = $this->profitAndLoss($from->toDateString(), $to->toDateString());
            $row = ['label' => $from->format('M Y'), 'from' => $from->toDateString(), 'to' => $to->toDateString(),
                'income' => $p['total_income'], 'cost_of_sales' => $p['total_cost_of_sales'], 'expenses' => $p['total_expenses'], 'profit' => $p['net_profit']];
            foreach ($tot as $k => $v) {
                $tot[$k] = Money::add($v, $row[$k]);
            }
            $months[] = $row;
        }

        return ['months' => $months, 'totals' => array_map(fn ($v) => Money::round($v, 3), $tot)];
    }

    // -----------------------------------------------------------------------------------

    /** @return array<int, array{0:string,1:string}> account_id => [debit, credit] */
    private function sums(?string $from, string $to, bool $excludeClosing = false): array
    {
        return JournalLine::query()
            ->when($from, fn ($q) => $q->whereDate('entry_date', '>=', $from))
            ->whereDate('entry_date', '<=', $to)
            ->when($excludeClosing, fn ($q) => $q->whereNotIn('journal_entry_id', JournalEntry::where('voucher_type', VoucherType::Closing->value)->select('id')))
            ->groupBy('account_id')
            ->select('account_id', DB::raw('SUM(debit) d'), DB::raw('SUM(credit) c'))
            ->get()->mapWithKeys(fn ($r) => [$r->account_id => [(string) $r->d, (string) $r->c]])->all();
    }

    private function accounts(array $types)
    {
        return Account::where('is_group', false)->whereIn('type', array_map(fn ($t) => $t->value, $types))->orderBy('code')->get();
    }

    private function total(array $rows): string
    {
        return Money::round(Money::add('0', ...array_column($rows, 'amount')), 3);
    }
}
