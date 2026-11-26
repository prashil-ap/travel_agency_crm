<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Day Book, Cash Book, Bank Book, Journal Book, General Ledger and customer/supplier ledgers.
 * Everything is read from journal_lines: there are no separately maintained totals, so every
 * book always agrees with the trial balance.
 */
class BooksService
{
    public function __construct(private LedgerService $ledger) {}

    /**
     * Chronological list of every voucher in the period with its lines.
     *
     * @param  array{voucher_type?:?string, account_id?:?int, posted_by?:?int}  $filters
     * @return array{entries:list<array>, debit_total:string, credit_total:string}
     */
    public function dayBook(string $from, string $to, array $filters = []): array
    {
        $entries = JournalEntry::with(['lines.account', 'poster'])
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->when($filters['voucher_type'] ?? null, fn (Builder $q, $t) => $q->where('voucher_type', $t))
            ->when($filters['posted_by'] ?? null, fn (Builder $q, $u) => $q->where('posted_by', $u))
            ->when($filters['account_id'] ?? null, fn (Builder $q, $a) => $q->whereHas('lines', fn ($l) => $l->where('account_id', $a)))
            ->orderBy('entry_date')->orderBy('id')->get();

        $dr = $cr = '0';
        $rows = [];
        foreach ($entries as $e) {
            $lines = [];
            foreach ($e->lines as $l) {
                $lines[] = ['account' => $l->account->label(), 'debit' => $l->debit, 'credit' => $l->credit, 'description' => $l->description];
                $dr = Money::add($dr, $l->debit);
                $cr = Money::add($cr, $l->credit);
            }
            $rows[] = [
                'id' => $e->id, 'date' => $e->entry_date->toDateString(), 'number' => $e->number,
                'type' => $e->voucher_type->label(), 'narration' => $e->narration, 'total' => $e->total,
                'posted_by' => $e->poster?->name ?? 'System', 'reversed' => $e->isReversed(), 'lines' => $lines,
                'reference' => $e->source_type ? class_basename($e->source_type).' #'.$e->source_id : null,
            ];
        }

        return ['entries' => $rows, 'debit_total' => Money::round($dr, 3), 'credit_total' => Money::round($cr, 3)];
    }

    /**
     * Cash Book / Bank Book for one cash or bank account: opening balance, every receipt and
     * payment with the contra account(s), daily totals and closing balance.
     *
     * @return array{account:string, opening:string, closing:string, receipts_total:string, payments_total:string, days:list<array>}
     */
    public function cashBankBook(Account $account, string $from, string $to): array
    {
        $opening = $this->ledger->accountTotals($account, null, Carbon::parse($from)->subDay()->toDateString())['balance'];

        $lines = JournalLine::with(['entry.lines.account'])
            ->where('account_id', $account->id)
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->orderBy('entry_date')->orderBy('journal_entry_id')->orderBy('line_no')->get();

        $days = [];
        $balance = $opening;
        $inTotal = $outTotal = '0';
        foreach ($lines->groupBy(fn ($l) => $l->entry_date->toDateString()) as $date => $dayLines) {
            $dayIn = $dayOut = '0';
            $rows = [];
            foreach ($dayLines as $l) {
                $contra = $l->entry->lines->where('id', '!=', $l->id)
                    ->filter(fn ($o) => (Money::compare($l->debit, '0') > 0) ? Money::compare($o->credit, '0') > 0 : Money::compare($o->debit, '0') > 0)
                    ->map(fn ($o) => $o->account->name)->unique()->implode(', ');
                $balance = Money::add($balance, Money::sub($l->debit, $l->credit));
                $dayIn = Money::add($dayIn, $l->debit);
                $dayOut = Money::add($dayOut, $l->credit);
                $rows[] = [
                    'number' => $l->entry->number, 'type' => $l->entry->voucher_type->label(),
                    'is_transfer' => $l->entry->voucher_type === VoucherType::Contra,
                    'particulars' => $contra ?: '-', 'narration' => $l->description ?: $l->entry->narration,
                    'receipt' => $l->debit, 'payment' => $l->credit, 'balance' => Money::round($balance, 3),
                    'journal_entry_id' => $l->journal_entry_id,
                ];
            }
            $inTotal = Money::add($inTotal, $dayIn);
            $outTotal = Money::add($outTotal, $dayOut);
            $days[] = ['date' => $date, 'rows' => $rows, 'receipts' => Money::round($dayIn, 3), 'payments' => Money::round($dayOut, 3), 'closing' => Money::round($balance, 3)];
        }

        return [
            'account' => $account->label(), 'currency' => $account->currency,
            'opening' => Money::round($opening, 3), 'closing' => Money::round($balance, 3),
            'receipts_total' => Money::round($inTotal, 3), 'payments_total' => Money::round($outTotal, 3), 'days' => $days,
        ];
    }

    /**
     * Journal Book: vouchers in debit/credit pair form (journals, opening, closing, reversals and
     * every automatically generated entry), with who posted them.
     */
    public function journalBook(string $from, string $to, ?string $voucherType = null): array
    {
        return $this->dayBook($from, $to, ['voucher_type' => $voucherType]);
    }

    /**
     * General Ledger: one section per account with movement (or a selection of accounts).
     *
     * @param  list<int>|null  $accountIds
     * @return list<array>
     */
    public function generalLedger(string $from, string $to, ?array $accountIds = null): array
    {
        $ids = $accountIds ?: JournalLine::whereDate('entry_date', '<=', $to)->distinct()->pluck('account_id')->all();
        $accounts = Account::whereIn('id', $ids)->where('is_group', false)->orderBy('code')->get();

        $sections = [];
        foreach ($accounts as $account) {
            $l = $this->ledger->accountLedger($account, $from, $to);
            if (! $l['lines'] && Money::compare($l['opening'], '0') === 0) {
                continue;
            }
            $sections[] = ['account' => $account->label(), 'account_id' => $account->id, 'normal' => $account->type->isDebitNormal() ? 'Dr' : 'Cr'] + $l;
        }

        return $sections;
    }

    /**
     * Customer or supplier ledger from party-tagged lines on receivable/payable/advance accounts.
     * Customer balance: + = customer owes us. Supplier balance: + = we owe the supplier.
     *
     * @return array{party:string, opening:string, closing:string, debit_total:string, credit_total:string, lines:list<array>}
     */
    public function partyLedger(Model $party, string $from, string $to): array
    {
        $customer = $party instanceof Customer;
        if (! $customer && ! $party instanceof Supplier) {
            throw new \InvalidArgumentException('Party must be a customer or supplier.');
        }

        $base = fn () => JournalLine::where('party_type', $party->getMorphClass())->where('party_id', $party->getKey());
        $sign = fn (string $d, string $c) => $customer ? Money::sub($d, $c) : Money::sub($c, $d);

        $o = $base()->whereDate('entry_date', '<', $from)->selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();
        $opening = $sign((string) $o->d, (string) $o->c);

        $rows = $base()->with(['entry', 'account'])->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->orderBy('entry_date')->orderBy('journal_entry_id')->orderBy('line_no')->get();

        $balance = $opening;
        $dr = $cr = '0';
        $lines = [];
        foreach ($rows as $l) {
            $balance = Money::add($balance, $sign($l->debit, $l->credit));
            $dr = Money::add($dr, $l->debit);
            $cr = Money::add($cr, $l->credit);
            $lines[] = [
                'date' => $l->entry_date->toDateString(), 'number' => $l->entry->number, 'type' => $l->entry->voucher_type->label(),
                'account' => $l->account->name, 'narration' => $l->description ?: $l->entry->narration,
                'debit' => $l->debit, 'credit' => $l->credit, 'balance' => Money::round($balance, 3), 'journal_entry_id' => $l->journal_entry_id,
            ];
        }

        return [
            'party' => "{$party->name} ({$party->code})", 'kind' => $customer ? 'customer' : 'supplier',
            'opening' => Money::round($opening, 3), 'closing' => Money::round($balance, 3),
            'debit_total' => Money::round($dr, 3), 'credit_total' => Money::round($cr, 3), 'lines' => $lines,
        ];
    }

    /** Postable cash or bank accounts. */
    public static function cashBankAccounts(string $subtype): \Illuminate\Support\Collection
    {
        return Account::where('subtype', $subtype)->where('is_group', false)->orderBy('code')->get();
    }
}
