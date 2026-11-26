<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Shared\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Read side of the ledger. Every balance is computed from journal_lines (nothing is stored), so
 * books, statements and dashboards can never drift from the journal.
 * Balances are "natural": positive means the account's normal side (debit for assets/expenses,
 * credit for liabilities/equity/income).
 */
class LedgerService
{
    /** @return array{debit:string, credit:string, balance:string} */
    public function accountTotals(Account $account, ?string $from = null, ?string $to = null): array
    {
        $row = JournalLine::where('account_id', $account->id)
            ->when($from, fn ($q) => $q->whereDate('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('entry_date', '<=', $to))
            ->selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();

        return $this->totals((string) $row->d, (string) $row->c, $account->type->isDebitNormal());
    }

    public function balance(Account $account, ?string $asAt = null): string
    {
        return $this->accountTotals($account, null, $asAt)['balance'];
    }

    /**
     * General-ledger view of one account.
     *
     * @return array{opening:string, closing:string, debit_total:string, credit_total:string, lines:list<array>}
     */
    public function accountLedger(Account $account, string $from, string $to): array
    {
        $debitNormal = $account->type->isDebitNormal();
        $opening = $this->accountTotals($account, null, date('Y-m-d', strtotime($from.' -1 day')))['balance'];

        $rows = JournalLine::with('entry')->where('account_id', $account->id)
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->orderBy('entry_date')->orderBy('journal_entry_id')->orderBy('line_no')->get();

        $running = $opening;
        $lines = [];
        $dr = $cr = '0';
        foreach ($rows as $l) {
            $delta = $debitNormal ? Money::sub($l->debit, $l->credit) : Money::sub($l->credit, $l->debit);
            $running = Money::add($running, $delta);
            $dr = Money::add($dr, $l->debit);
            $cr = Money::add($cr, $l->credit);
            $lines[] = [
                'date' => $l->entry_date->toDateString(),
                'number' => $l->entry->number,
                'voucher_type' => $l->entry->voucher_type->label(),
                'narration' => $l->description ?: $l->entry->narration,
                'debit' => $l->debit,
                'credit' => $l->credit,
                'balance' => Money::round($running, 3),
                'journal_entry_id' => $l->journal_entry_id,
            ];
        }

        return [
            'opening' => Money::round($opening, 3), 'closing' => Money::round($running, 3),
            'debit_total' => Money::round($dr, 3), 'credit_total' => Money::round($cr, 3), 'lines' => $lines,
        ];
    }

    /**
     * Trial balance as at a date: every postable account with a balance, shown in the debit or
     * credit column. Debit and credit totals are always equal for a balanced journal.
     *
     * @return array{rows:list<array{account:Account, debit:string, credit:string}>, debit_total:string, credit_total:string}
     */
    public function trialBalance(string $asAt, ?string $from = null): array
    {
        $sums = JournalLine::query()
            ->when($from, fn ($q) => $q->whereDate('entry_date', '>=', $from))
            ->whereDate('entry_date', '<=', $asAt)
            ->groupBy('account_id')
            ->select('account_id', DB::raw('SUM(debit) d'), DB::raw('SUM(credit) c'))
            ->get()->keyBy('account_id');

        $rows = [];
        $dt = $ct = '0';
        foreach (Account::where('is_group', false)->orderBy('code')->get() as $account) {
            $s = $sums[$account->id] ?? null;
            if (! $s) {
                continue;
            }
            $net = Money::sub((string) $s->d, (string) $s->c); // + = debit balance
            if (Money::compare($net, '0') === 0) {
                continue;
            }
            $debit = Money::compare($net, '0') > 0 ? Money::round($net, 3) : '0.000';
            $credit = Money::compare($net, '0') < 0 ? Money::round(Money::sub('0', $net), 3) : '0.000';
            $dt = Money::add($dt, $debit);
            $ct = Money::add($ct, $credit);
            $rows[] = ['account' => $account, 'debit' => $debit, 'credit' => $credit];
        }

        return ['rows' => $rows, 'debit_total' => Money::round($dt, 3), 'credit_total' => Money::round($ct, 3)];
    }

    /** Balance owed by a customer (+) / to a supplier (+) across their sub-ledger lines. */
    public function partyBalance(Model $party, ?string $asAt = null, ?Account $account = null): string
    {
        $row = JournalLine::where('party_type', $party->getMorphClass())->where('party_id', $party->getKey())
            ->when($account, fn ($q) => $q->where('account_id', $account->id))
            ->when($asAt, fn ($q) => $q->whereDate('entry_date', '<=', $asAt))
            ->selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();

        $customer = $party instanceof \App\Domain\Parties\Models\Customer;

        return Money::round($customer ? Money::sub((string) $row->d, (string) $row->c) : Money::sub((string) $row->c, (string) $row->d), 3);
    }

    private function totals(string $d, string $c, bool $debitNormal): array
    {
        return [
            'debit' => Money::round($d, 3),
            'credit' => Money::round($c, 3),
            'balance' => Money::round($debitNormal ? Money::sub($d, $c) : Money::sub($c, $d), 3),
        ];
    }
}
