<?php

namespace App\Domain\Expenses\Services;

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Expenses\Enums\ExpensePaymentMethod;
use App\Domain\Expenses\Enums\ExpensePaymentStatus;
use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Expenses\Exceptions\ExpenseRuleViolation;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Expenses\Models\ExpensePayment;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Shared\Money\Money;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Staff\SeparationOfDuties;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Expense workflow: draft → pending verification (numbered) → approved (posted) | rejected → (void).
 *
 * Posting on approval, in base currency, idempotent ("expense:{id}"):
 *   Dr expense account (category)  net
 *   Dr VAT input                   tax
 *   Cr cash/bank                   amount paid now (cash, bank, card, partial)
 *   Cr supplier payables (party) / accrued expenses   the unpaid remainder (credit, partial)
 * Later payments: Dr payables/accrued, Cr cash/bank ("expense_payment:{id}").
 * Void reverses the posting; nothing posted is ever edited.
 */
class ExpenseService
{
    public function __construct(
        private PostingService $posting,
        private ExchangeRateService $fx,
        private DocumentNumberer $numbers,
        private SeparationOfDuties $sod,
        private AuditLogger $audit,
    ) {}

    /** @param array<string,mixed> $data form data incl. amount, paid_at_entry */
    public function saveDraft(array $data, ?Expense $expense = null, bool $authorize = true): Expense
    {
        if ($expense && ! $expense->status->isEditable()) {
            throw new ExpenseRuleViolation('Only draft or rejected expenses can be edited.');
        }
        if ($authorize && ! ($expense
            ? auth()->user()?->can('update', $expense)
            : auth()->user()?->can('expenses.create'))) {
            throw new AuthorizationException('You are not allowed to do this.');
        }

        return DB::transaction(function () use ($data, $expense) {
            $expense ??= new Expense;
            $old = $expense->exists ? $expense->only(['amount', 'total', 'expense_category_id', 'payment_method']) : null;

            $expense->fill(\Illuminate\Support\Arr::only($data, $expense->getFillable()));
            $expense->currency = strtoupper($data['currency'] ?? $this->fx->baseCurrency());
            $this->calculate($expense, (string) ($data['amount'] ?? '0'), (string) ($data['paid_at_entry'] ?? '0'));
            if (! $expense->exists) {
                $expense->status = ExpenseStatus::Draft;
                $expense->payment_status = ExpensePaymentStatus::Unpaid;
                $expense->created_by = auth()->id();
                foreach (['recurring_expense_id', 'recurring_period'] as $k) {
                    if (isset($data[$k])) {
                        $expense->{$k} = $data[$k];
                    }
                }
            }
            $expense->save();
            $this->audit->log($old ? 'expense.updated' : 'expense.created', $expense, $old,
                $expense->only(['amount', 'total', 'expense_category_id', 'payment_method']));

            return $expense;
        });
    }

    /** Draft/rejected → pending verification; assigns the EXP- number once. */
    public function submit(Expense $expense): Expense
    {
        $this->can('expenses.create');

        return DB::transaction(function () use ($expense) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->id);
            if (! $expense->status->isEditable()) {
                throw new ExpenseRuleViolation('Only draft or rejected expenses can be submitted.');
            }
            $this->validateForPosting($expense);
            $expense->number ??= $this->numbers->next('expense');
            $expense->status = ExpenseStatus::PendingVerification;
            $expense->submitted_at = now();
            $expense->rejection_reason = null;
            $expense->save();
            $this->audit->log('expense.submitted', $expense, null, ['number' => $expense->number]);

            return $expense;
        });
    }

    public function approve(Expense $expense): Expense
    {
        $this->can('expenses.approve');
        $this->sod->assertNotCreator(auth()->user(), $expense);

        return DB::transaction(function () use ($expense) {
            $expense = Expense::lockForUpdate()->with(['category', 'supplier'])->findOrFail($expense->id);
            if ($expense->status !== ExpenseStatus::PendingVerification) {
                throw new ExpenseRuleViolation('Only expenses pending verification can be approved.');
            }
            $this->validateForPosting($expense);

            $entry = $this->posting->post(
                VoucherType::Expense, $expense->expense_date, $this->narration($expense),
                $this->approvalLines($expense), $expense, "expense:{$expense->id}",
            );

            $expense->status = ExpenseStatus::Approved;
            $expense->verified_by = auth()->id();
            $expense->verified_at = now();
            $expense->journal_entry_id = $entry->id;
            $expense->payment_status = $this->paymentStatus($expense);
            $expense->save();
            $this->audit->log('expense.approved', $expense, null, ['journal_entry' => $entry->number]);

            return $expense;
        });
    }

    public function reject(Expense $expense, string $reason): Expense
    {
        $this->can('expenses.approve');
        $this->sod->assertNotCreator(auth()->user(), $expense);
        if (trim($reason) === '') {
            throw new ExpenseRuleViolation('Give a reason for rejecting.');
        }

        return DB::transaction(function () use ($expense, $reason) {
            $expense = Expense::lockForUpdate()->findOrFail($expense->id);
            if ($expense->status !== ExpenseStatus::PendingVerification) {
                throw new ExpenseRuleViolation('Only expenses pending verification can be rejected.');
            }
            $expense->status = ExpenseStatus::Rejected;
            $expense->rejection_reason = $reason;
            $expense->verified_by = auth()->id();
            $expense->verified_at = now();
            $expense->save();
            $this->audit->log('expense.rejected', $expense, null, ['reason' => $reason]);

            return $expense;
        });
    }

    /** Pay (part of) an approved credit / partly-paid expense. Amount in the expense currency. */
    public function recordPayment(Expense $expense, int $accountId, string $amount, string $date, ?string $reference = null): ExpensePayment
    {
        $this->can('expenses.approve');

        return DB::transaction(function () use ($expense, $accountId, $amount, $date, $reference) {
            $expense = Expense::lockForUpdate()->with('supplier')->findOrFail($expense->id);
            if ($expense->status !== ExpenseStatus::Approved) {
                throw new ExpenseRuleViolation('Payments can only be recorded against approved expenses.');
            }
            $amount = Money::round($amount, 3);
            if (Money::compare($amount, '0') <= 0) {
                throw new ExpenseRuleViolation('Amount must be greater than zero.');
            }
            if (Money::compare($amount, $expense->balanceDue()) > 0) {
                throw new ExpenseRuleViolation('Amount exceeds the balance due ('.$expense->balanceDue().' '.$expense->currency.').');
            }
            $cash = $this->cashBank($accountId);

            $payment = new ExpensePayment([
                'expense_id' => $expense->id, 'payment_date' => $date, 'account_id' => $cash->id,
                'amount' => $amount, 'reference' => $reference, 'created_by' => auth()->id(),
            ]);
            $payment->save();

            $base = $this->base($amount, $expense);
            $entry = $this->posting->post(VoucherType::Payment, $date, 'Payment for '.$expense->number, [
                ['account' => $this->liability($expense), 'debit' => $base, 'party' => $expense->supplier, 'description' => $expense->number],
                ['account' => $cash, 'credit' => $base, 'description' => $reference ?? $expense->number],
            ], $payment, "expense_payment:{$payment->id}");

            $payment->journal_entry_id = $entry->id;
            $payment->save();
            $expense->unsetRelation('payments');
            $expense->payment_status = $this->paymentStatus($expense);
            $expense->save();
            $this->audit->log('expense.payment_recorded', $expense, null, ['amount' => $amount, 'journal_entry' => $entry->number]);

            return $payment;
        });
    }

    /** Reverse an approved expense. Not allowed once later payments exist (reverse those first in Accounting). */
    public function void(Expense $expense, string $reason): Expense
    {
        $this->can('expenses.approve');
        if (trim($reason) === '') {
            throw new ExpenseRuleViolation('Give a reason for voiding.');
        }

        return DB::transaction(function () use ($expense, $reason) {
            $expense = Expense::lockForUpdate()->with('journalEntry')->findOrFail($expense->id);
            if ($expense->status !== ExpenseStatus::Approved) {
                throw new ExpenseRuleViolation('Only approved expenses can be voided.');
            }
            if ($expense->payments()->exists()) {
                throw new ExpenseRuleViolation('This expense has later payments recorded; it cannot be voided.');
            }
            $this->posting->reverse($expense->journalEntry, now()->toDateString(), "Void {$expense->number}: {$reason}");
            $expense->status = ExpenseStatus::Void;
            $expense->voided_at = now();
            $expense->void_reason = $reason;
            $expense->save();
            $this->audit->log('expense.voided', $expense, null, ['reason' => $reason]);

            return $expense;
        });
    }

    public function deleteDraft(Expense $expense): void
    {
        if (! auth()->user()?->can('delete', $expense)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
        if ($expense->number !== null || $expense->status !== ExpenseStatus::Draft) {
            throw new ExpenseRuleViolation('Only unsubmitted drafts can be deleted.');
        }
        $this->audit->log('expense.deleted', $expense, $expense->only(['amount', 'description']));
        $expense->delete();
    }

    // ---------------------------------------------------------------------------------------

    private function calculate(Expense $e, string $amount, string $paidNow): void
    {
        $amount = Money::round($amount, 3);
        if (Money::compare($amount, '0') <= 0) {
            throw new ExpenseRuleViolation('Amount must be greater than zero.');
        }
        $rate = $e->tax_rate_id ? (string) TaxRate::findOrFail($e->tax_rate_id)->rate : '0';
        $tax = Money::round(Money::mul($amount, Money::mul($rate, '0.01')), 3);
        $total = Money::round(Money::add($amount, $tax), 3);
        $fx = $e->currency === $this->fx->baseCurrency()
            ? ['rate' => '1', 'base_amount' => $total]
            : $this->fx->toBase($total, $e->currency, $e->expense_date ?? now());

        $method = $e->payment_method instanceof ExpensePaymentMethod ? $e->payment_method : ExpensePaymentMethod::from((string) $e->payment_method);
        $paid = match ($method) {
            ExpensePaymentMethod::Credit => '0',
            ExpensePaymentMethod::Partial => Money::round($paidNow, 3),
            default => $total,
        };
        if ($method === ExpensePaymentMethod::Partial && (Money::compare($paid, '0') <= 0 || Money::compare($paid, $total) >= 0)) {
            throw new ExpenseRuleViolation('For a partial payment, the amount paid now must be more than zero and less than the total.');
        }

        $e->amount = $amount;
        $e->tax_rate = $rate;
        $e->tax_amount = $tax;
        $e->total = $total;
        $e->exchange_rate = $fx['rate'];
        $e->total_base = $fx['base_amount'];
        $e->paid_at_entry = $paid;
        if (! $method->paysNow()) {
            $e->paid_from_account_id = null;
        }
    }

    private function validateForPosting(Expense $e): void
    {
        $category = ExpenseCategory::find($e->expense_category_id);
        if (! $category || $category->is_group || ! $category->is_active) {
            throw new ExpenseRuleViolation('Choose an active expense category.');
        }
        if (! $category->account_id) {
            throw new ExpenseRuleViolation("The category \"{$category->name}\" has no ledger account. Map it under Expense categories.");
        }
        if ($e->payment_method->paysNow()) {
            $this->cashBank((int) $e->paid_from_account_id);
        }
    }

    /** @return list<array> */
    private function approvalLines(Expense $e): array
    {
        $totalBase = Money::round($e->total_base, 3);
        $taxBase = $this->base($e->tax_amount, $e);
        $netBase = Money::round(Money::sub($totalBase, $taxBase), 3); // absorbs rounding so the entry balances
        $paidBase = Money::compare($e->paid_at_entry, $e->total) === 0 ? $totalBase : $this->base($e->paid_at_entry, $e);
        $unpaidBase = Money::round(Money::sub($totalBase, $paidBase), 3);
        $desc = $e->description;

        $lines = [['account' => (int) $e->category->account_id, 'debit' => $netBase, 'description' => $desc]];
        if (Money::compare($taxBase, '0') > 0) {
            $lines[] = ['account' => AccountKeys::account('vat_input'), 'debit' => $taxBase, 'description' => 'VAT on '.$e->number];
        }
        if (Money::compare($paidBase, '0') > 0) {
            $lines[] = ['account' => (int) $e->paid_from_account_id, 'credit' => $paidBase, 'description' => $e->reference ?? $desc];
        }
        if (Money::compare($unpaidBase, '0') > 0) {
            $lines[] = ['account' => $this->liability($e), 'credit' => $unpaidBase, 'party' => $e->supplier, 'description' => $desc];
        }

        return $lines;
    }

    /** Supplier payables when a supplier is set, otherwise accrued expenses. */
    private function liability(Expense $e): Account
    {
        return AccountKeys::account($e->supplier_id ? 'payables' : 'accrued_expenses');
    }

    private function base(string $amount, Expense $e): string
    {
        return Money::round(Money::mul($amount, $e->exchange_rate), 3);
    }

    private function paymentStatus(Expense $e): ExpensePaymentStatus
    {
        $paid = $e->paidTotal();

        return match (true) {
            Money::compare($paid, $e->total) >= 0 => ExpensePaymentStatus::Paid,
            Money::compare($paid, '0') > 0 => ExpensePaymentStatus::PartiallyPaid,
            default => ExpensePaymentStatus::Unpaid,
        };
    }

    private function cashBank(int $id): Account
    {
        $a = Account::find($id);
        if (! $a || ! in_array($a->subtype, ['cash', 'bank'], true) || $a->is_group || ! $a->is_active) {
            throw new ExpenseRuleViolation('Select the cash or bank account the expense is paid from.');
        }

        return $a;
    }

    private function narration(Expense $e): string
    {
        return trim("{$e->number} ".($e->paid_to ?: $e->supplier?->name).' – '.$e->description);
    }

    private function can(string $ability): void
    {
        if (! auth()->user()?->can($ability)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
