<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Audit\AuditLogger;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Money\Money;
use App\Domain\Shared\Numbering\DocumentNumberer;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY way anything reaches the ledger. Every module (billing, expenses, tickets...) builds
 * lines and calls post(). Guarantees:
 *   - at least two lines, each strictly debit OR credit, positive, 3-decimal base amounts;
 *   - total debits == total credits (exact);
 *   - accounts are the tenant's own, active, non-group;
 *   - the date falls in an OPEN accounting period;
 *   - idempotent: the same idempotency key returns the existing entry, never a second one
 *     (also enforced by a unique index, so concurrent retries cannot double-post);
 *   - entries are immutable; corrections are reversal entries.
 *
 * Authorisation is the caller's responsibility (automatic postings run on behalf of the
 * business action that triggered them); manual journals check accounting.journal in
 * JournalVoucherService.
 */
class PostingService
{
    public function __construct(
        private PeriodService $periods,
        private DocumentNumberer $numbers,
        private AuditLogger $audit,
    ) {}

    /**
     * Run every posting rule without writing anything (balanced, valid accounts/parties, open
     * period). Used when an entry is submitted for verification, so errors surface immediately.
     *
     * @return string total debit
     */
    public function validate(CarbonInterface|string $date, string $narration, array $lines): string
    {
        if (trim($narration) === '') {
            throw new PostingRejected('A narration is required.');
        }
        $prepared = $this->prepareLines($lines);
        $this->periods->openPeriodFor(Carbon::parse($date)->toDateString());

        return Money::round(Money::add('0', ...array_column($prepared, 'debit')), 3);
    }

    /**
     * @param  list<array{account: Account|int, debit?: string|int|float, credit?: string|int|float, description?: ?string, party?: ?Model, currency?: ?string, foreign_amount?: string|int|float|null, exchange_rate?: string|null}>  $lines
     */
    public function post(
        VoucherType $type,
        CarbonInterface|string $date,
        string $narration,
        array $lines,
        ?Model $source = null,
        ?string $idempotencyKey = null,
        ?JournalEntry $reversalOf = null,
    ): JournalEntry {
        if ($idempotencyKey !== null && ($existing = JournalEntry::where('idempotency_key', $idempotencyKey)->first())) {
            return $existing; // already posted: safe retry
        }

        $narration = trim($narration);
        if ($narration === '') {
            throw new PostingRejected('A narration is required.');
        }
        $date = Carbon::parse($date)->toDateString();
        $prepared = $this->prepareLines($lines);

        try {
            return DB::transaction(function () use ($type, $date, $narration, $prepared, $source, $idempotencyKey, $reversalOf) {
                $period = $this->periods->openPeriodFor($date);
                $total = Money::round(Money::add('0', ...array_column($prepared, 'debit')), 3);

                $entry = new JournalEntry;
                $entry->forceFill([
                    'number' => $this->numbers->next('jv_'.$type->value),
                    'entry_date' => $date,
                    'accounting_period_id' => $period->id,
                    'voucher_type' => $type,
                    'narration' => mb_substr($narration, 0, 500),
                    'source_type' => $source?->getMorphClass(),
                    'source_id' => $source?->getKey(),
                    'idempotency_key' => $idempotencyKey,
                    'total' => $total,
                    'reversal_of_id' => $reversalOf?->id,
                    'posted_by' => auth()->id(),
                    'posted_at' => now(),
                ])->save();

                foreach ($prepared as $i => $l) {
                    (new JournalLine)->forceFill([
                        'journal_entry_id' => $entry->id,
                        'line_no' => $i + 1,
                        'account_id' => $l['account']->id,
                        'debit' => $l['debit'],
                        'credit' => $l['credit'],
                        'currency' => $l['currency'],
                        'foreign_amount' => $l['foreign_amount'],
                        'exchange_rate' => $l['exchange_rate'],
                        'party_type' => $l['party']?->getMorphClass(),
                        'party_id' => $l['party']?->getKey(),
                        'description' => $l['description'],
                        'entry_date' => $date,
                    ])->save();
                }

                $this->audit->log('accounting.posted', $entry, null, [
                    'number' => $entry->number, 'type' => $type->value, 'date' => $date, 'total' => $total,
                    'source' => $source ? class_basename($source).'#'.$source->getKey() : null,
                ]);

                return $entry->load('lines');
            });
        } catch (QueryException $e) {
            // Lost a race on the idempotency key: the other request posted it; return that entry.
            if ($idempotencyKey !== null && ($existing = JournalEntry::where('idempotency_key', $idempotencyKey)->first())) {
                return $existing;
            }
            throw $e;
        }
    }

    /** Post the exact mirror of an entry (debits <-> credits), linking both. */
    public function reverse(JournalEntry $entry, CarbonInterface|string $date, string $reason): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $reason) {
            $entry = JournalEntry::lockForUpdate()->findOrFail($entry->id);
            if ($entry->isReversed()) {
                throw new PostingRejected("{$entry->number} has already been reversed.");
            }
            if ($entry->reversal_of_id) {
                throw new PostingRejected('A reversal entry cannot itself be reversed; post a new entry instead.');
            }
            if (trim($reason) === '') {
                throw new PostingRejected('A reason is required.');
            }

            $lines = $entry->lines()->with(['account', 'party'])->get()->map(fn (JournalLine $l) => [
                'account' => $l->account,
                'debit' => $l->credit,
                'credit' => $l->debit,
                'description' => $l->description,
                'party' => $l->party,
                'currency' => $l->currency,
                'foreign_amount' => $l->foreign_amount,
                'exchange_rate' => $l->exchange_rate,
            ])->all();

            $reversal = $this->post(VoucherType::Reversal, $date, "Reversal of {$entry->number}: ".trim($reason), $lines,
                source: $entry->source_type ? $entry->source : null, idempotencyKey: "reversal:{$entry->id}", reversalOf: $entry);

            $entry->forceFill(['reversed_by_id' => $reversal->id])->save();

            return $reversal;
        });
    }

    /** @return list<array> */
    private function prepareLines(array $lines): array
    {
        if (count($lines) < 2) {
            throw new PostingRejected('A journal entry needs at least two lines.');
        }

        $prepared = [];
        $debits = $credits = '0';
        foreach (array_values($lines) as $i => $l) {
            $n = $i + 1;
            $account = $l['account'] instanceof Account ? Account::find($l['account']->id) : Account::find($l['account'] ?? null);
            if (! $account) {
                throw new PostingRejected("Line {$n}: account not found.");
            }
            if ($account->is_group) {
                throw new PostingRejected("Line {$n}: {$account->label()} is a group account and cannot be posted to.");
            }
            if (! $account->is_active) {
                throw new PostingRejected("Line {$n}: {$account->label()} is inactive.");
            }

            $debit = Money::round($l['debit'] ?? '0', 3);
            $credit = Money::round($l['credit'] ?? '0', 3);
            if (Money::compare($debit, '0') < 0 || Money::compare($credit, '0') < 0) {
                throw new PostingRejected("Line {$n}: amounts cannot be negative.");
            }
            $hasDebit = Money::compare($debit, '0') > 0;
            $hasCredit = Money::compare($credit, '0') > 0;
            if ($hasDebit === $hasCredit) {
                throw new PostingRejected("Line {$n}: enter either a debit or a credit amount.");
            }

            $party = $l['party'] ?? null;
            if ($party !== null && ! ($party instanceof Customer || $party instanceof Supplier)) {
                throw new PostingRejected("Line {$n}: invalid party.");
            }
            if ($party !== null && ! $party::query()->withoutGlobalScope(\Illuminate\Database\Eloquent\SoftDeletingScope::class)->whereKey($party->getKey())->exists()) {
                throw new PostingRejected("Line {$n}: party does not belong to this organisation.");
            }

            $debits = Money::add($debits, $debit);
            $credits = Money::add($credits, $credit);
            $prepared[] = [
                'account' => $account, 'debit' => $debit, 'credit' => $credit, 'party' => $party,
                'description' => isset($l['description']) ? mb_substr((string) $l['description'], 0, 500) : null,
                'currency' => $l['currency'] ?? null,
                'foreign_amount' => isset($l['foreign_amount']) ? Money::round($l['foreign_amount'], 3) : null,
                'exchange_rate' => $l['exchange_rate'] ?? null,
            ];
        }

        if (Money::compare($debits, $credits) !== 0) {
            throw new PostingRejected('The entry does not balance: debits '.Money::round($debits, 3).' ≠ credits '.Money::round($credits, 3).'.');
        }

        return $prepared;
    }
}
