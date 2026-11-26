<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\FiscalYear;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * User-facing accounting actions: manual journal vouchers, reversals, opening balances and
 * year-end closing. (Accountant verification of manual vouchers is added in Phase 15.)
 */
class JournalVoucherService
{
    public function __construct(private PostingService $posting, private LedgerService $ledger, private PeriodService $periods, private PostingGateway $gateway) {}

    /** @param list<array{account_id:int, debit?:string, credit?:string, description?:?string, party?:?string}> $lines party = "customer:ID" | "supplier:ID" */
    public function postManual(string $date, string $narration, array $lines): JournalEntry|PostingRequest
    {
        $this->authorize('accounting.journal');

        return $this->gateway->submit('journal', VoucherType::Journal, $date, $narration, $this->mapLines($lines));
    }

    public function reverse(JournalEntry $entry, string $date, string $reason): JournalEntry
    {
        $this->authorize('accounting.reverse');

        return $this->posting->reverse($entry, $date, $reason);
    }

    /**
     * Opening balances at the start of a fiscal year. Enter balances as debits/credits; any
     * difference is balanced automatically against Opening balance equity. One posting per year
     * (to change it, reverse it and post again).
     */
    public function postOpeningBalances(FiscalYear $year, array $lines): JournalEntry
    {
        $this->authorize('accounting.periods');
        if ($year->isClosed()) {
            throw new PostingRejected('This fiscal year is closed.');
        }
        $existing = JournalEntry::where('idempotency_key', "opening:{$year->id}")->first();
        if ($existing && ! $existing->isReversed()) {
            throw new PostingRejected("Opening balances are already posted ({$existing->number}). Reverse them to post again.");
        }

        $mapped = $this->mapLines(array_values(array_filter($lines, fn ($l) => Money::compare($l['debit'] ?? '0', '0') > 0 || Money::compare($l['credit'] ?? '0', '0') > 0)));
        if (! $mapped) {
            throw new PostingRejected('Enter at least one opening balance.');
        }
        $diff = Money::sub(Money::add('0', ...array_map(fn ($l) => $l['debit'] ?? '0', $mapped)), Money::add('0', ...array_map(fn ($l) => $l['credit'] ?? '0', $mapped)));
        if (Money::compare($diff, '0') !== 0) {
            $equity = AccountKeys::account('opening_equity');
            $mapped[] = Money::compare($diff, '0') > 0
                ? ['account' => $equity, 'credit' => Money::round($diff, 3), 'description' => 'Opening balance difference']
                : ['account' => $equity, 'debit' => Money::round(Money::sub('0', $diff), 3), 'description' => 'Opening balance difference'];
        }

        $key = $existing ? "opening:{$year->id}:".now()->timestamp : "opening:{$year->id}";

        return $this->posting->post(VoucherType::Opening, $year->start_date, "Opening balances {$year->name}", $mapped, source: $year, idempotencyKey: $key);
    }

    /**
     * Year-end close: transfer the year's income and expense balances to Retained earnings,
     * then close every period of the year. Creates the next fiscal year if missing.
     */
    public function closeYear(FiscalYear $year): ?JournalEntry
    {
        $this->authorize('accounting.periods');

        return DB::transaction(function () use ($year) {
            $year = FiscalYear::lockForUpdate()->findOrFail($year->id);
            if ($year->isClosed()) {
                throw new PostingRejected("{$year->name} is already closed.");
            }
            $last = $year->periods()->get()->last();
            if (! $last->isOpen()) {
                throw new PostingRejected("Reopen {$last->name} to post the closing entry.");
            }

            $from = $year->start_date->toDateString();
            $to = $year->end_date->toDateString();
            $lines = [];
            $net = '0'; // + = profit (credit balance)
            foreach (Account::where('is_group', false)->whereIn('type', [AccountType::Income->value, AccountType::Expense->value])->get() as $account) {
                $t = $this->ledger->accountTotals($account, $from, $to);
                $signed = Money::sub($t['credit'], $t['debit']); // + = credit balance
                if (Money::compare($signed, '0') === 0) {
                    continue;
                }
                $lines[] = Money::compare($signed, '0') > 0
                    ? ['account' => $account, 'debit' => Money::round($signed, 3), 'description' => 'Close to retained earnings']
                    : ['account' => $account, 'credit' => Money::round(Money::sub('0', $signed), 3), 'description' => 'Close to retained earnings'];
                $net = Money::add($net, $signed);
            }

            $entry = null;
            if ($lines) {
                $retained = AccountKeys::account('retained_earnings');
                $lines[] = Money::compare($net, '0') >= 0
                    ? ['account' => $retained, 'credit' => Money::round($net, 3), 'description' => 'Profit for the year']
                    : ['account' => $retained, 'debit' => Money::round(Money::sub('0', $net), 3), 'description' => 'Loss for the year'];
                $lines = array_values(array_filter($lines, fn ($l) => Money::compare($l['debit'] ?? $l['credit'] ?? '0', '0') > 0));
                $entry = count($lines) >= 2
                    ? $this->posting->post(VoucherType::Closing, $to, "Year-end closing {$year->name}", $lines, source: $year, idempotencyKey: "closing:{$year->id}")
                    : null;
            }

            $year->periods()->update(['status' => 'closed']);
            $year->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => auth()->id()])->save();
            $this->periods->ensureYearFor($year->end_date->copy()->addDay());

            app(\App\Domain\Audit\AuditLogger::class)->log('accounting.year_closed', $year, null, ['closing_entry' => $entry?->number, 'net_result' => Money::round($net, 3)]);

            return $entry;
        });
    }

    private function mapLines(array $lines): array
    {
        return array_map(function ($l) {
            $party = null;
            if (! empty($l['party'])) {
                [$kind, $id] = array_pad(explode(':', $l['party'], 2), 2, null);
                $party = match ($kind) {
                    'customer' => Customer::withTrashed()->find($id),
                    'supplier' => Supplier::withTrashed()->find($id),
                    default => null,
                } ?? throw new PostingRejected('Invalid customer/supplier on a line.');
            }

            return [
                'account' => (int) ($l['account_id'] ?? 0),
                'debit' => (string) ($l['debit'] ?? '0') ?: '0',
                'credit' => (string) ($l['credit'] ?? '0') ?: '0',
                'description' => $l['description'] ?? null,
                'party' => $party,
            ];
        }, $lines);
    }

    private function authorize(string $permission): void
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
