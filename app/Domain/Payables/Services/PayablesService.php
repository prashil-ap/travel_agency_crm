<?php

namespace App\Domain\Payables\Services;

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Exceptions\PayablesRuleViolation;
use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Payables\Models\SupplierBillLine;
use App\Domain\Payables\Models\SupplierPayment;
use App\Domain\Payables\Models\SupplierPaymentAllocation;
use App\Domain\Shared\Money\Money;
use App\Domain\Shared\Numbering\DocumentNumberer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Supplier credit: bills (credit purchases) and payments with partial / split settlement.
 * Posting (base currency, idempotent, when the Accounting module is on):
 *   bill     Dr cost/expense lines, Dr VAT input        Cr supplier payables (party)
 *   payment  Dr supplier payables (party)                Cr cash / bank
 * Unallocated payment value is a supplier advance (a debit on the supplier's payable balance).
 * Supplier credit is kept entirely apart from customer credit.
 */
class PayablesService
{
    public function __construct(
        private PostingService $posting,
        private ModuleAccess $modules,
        private ExchangeRateService $fx,
        private DocumentNumberer $numbers,
        private AuditLogger $audit,
        private \App\Domain\Accounting\Services\PostingGateway $gateway,
    ) {}

    // ============================================================ bills

    /**
     * @param array{supplier_id:int, supplier_reference?:?string, bill_date:string, due_date?:?string, currency?:string, notes?:?string} $data
     * @param list<array{account_id:int, description:string, amount:string, tax_rate_id?:?int}> $lines
     */
    public function saveBill(array $data, array $lines, ?SupplierBill $bill = null): SupplierBill
    {
        $this->can('suppliers.bills');
        if ($bill && $bill->status !== BillStatus::Draft) {
            throw new PayablesRuleViolation('Only draft bills can be edited.');
        }
        $supplier = Supplier::find($data['supplier_id'] ?? null) ?? throw new PayablesRuleViolation('Select a supplier.');
        $lines = array_values(array_filter($lines, fn ($l) => ! empty($l['account_id']) || Money::compare($l['amount'] ?? '0', '0') > 0));
        if (! $lines) {
            throw new PayablesRuleViolation('Add at least one line.');
        }

        return DB::transaction(function () use ($data, $lines, $bill, $supplier) {
            $bill ??= new SupplierBill;
            $bill->fill(Arr::only($data, $bill->getFillable()));
            $bill->currency = strtoupper($data['currency'] ?? $supplier->currency ?? $this->fx->baseCurrency());
            $bill->due_date = $data['due_date'] ?? \Illuminate\Support\Carbon::parse($data['bill_date'])->addDays((int) $supplier->payment_terms_days)->toDateString();
            if (\Illuminate\Support\Carbon::parse($bill->due_date)->lt(\Illuminate\Support\Carbon::parse($bill->bill_date))) {
                throw new PayablesRuleViolation('The due date cannot be before the bill date.');
            }
            if (! $bill->exists) {
                $bill->status = BillStatus::Draft;
                $bill->created_by = auth()->id();
            }
            $bill->save();

            $bill->lines()->delete();
            $subtotal = $tax = '0';
            foreach ($lines as $i => $l) {
                $n = $i + 1;
                $account = Account::find($l['account_id'] ?? null);
                if (! $account || $account->is_group || ! $account->is_active || in_array($account->subtype, ['cash', 'bank', 'payable', 'receivable'], true)) {
                    throw new PayablesRuleViolation("Line {$n}: choose a cost, expense or asset account.");
                }
                $amount = Money::round($l['amount'] ?? '0', 3);
                if (Money::compare($amount, '0') <= 0) {
                    throw new PayablesRuleViolation("Line {$n}: amount must be greater than zero.");
                }
                $rate = ! empty($l['tax_rate_id']) ? (string) TaxRate::findOrFail($l['tax_rate_id'])->rate : '0';
                $lineTax = Money::round(Money::mul($amount, Money::mul($rate, '0.01')), 3);
                SupplierBillLine::create([
                    'supplier_bill_id' => $bill->id, 'line_no' => $n, 'account_id' => $account->id,
                    'description' => trim((string) ($l['description'] ?? '')) ?: $account->name, 'amount' => $amount,
                    'tax_rate_id' => $l['tax_rate_id'] ?? null, 'tax_rate' => $rate, 'tax_amount' => $lineTax,
                    'line_total' => Money::round(Money::add($amount, $lineTax), 3),
                ]);
                $subtotal = Money::add($subtotal, $amount);
                $tax = Money::add($tax, $lineTax);
            }
            $bill->forceFill([
                'subtotal' => Money::round($subtotal, 3), 'tax_total' => Money::round($tax, 3),
                'total' => Money::round(Money::add($subtotal, $tax), 3),
            ])->save();

            return $bill->load('lines');
        });
    }

    public function postBill(SupplierBill $bill): SupplierBill
    {
        $this->can('suppliers.bills');

        return DB::transaction(function () use ($bill) {
            $bill = SupplierBill::lockForUpdate()->with(['lines', 'supplier'])->findOrFail($bill->id);
            if ($bill->status !== BillStatus::Draft) {
                throw new PayablesRuleViolation('This bill is already posted.');
            }
            if ($bill->supplier_reference && SupplierBill::where('supplier_id', $bill->supplier_id)->where('supplier_reference', $bill->supplier_reference)
                ->where('id', '!=', $bill->id)->where('status', '!=', BillStatus::Void->value)->whereNotNull('number')->exists()) {
                throw new PayablesRuleViolation("Bill {$bill->supplier_reference} from this supplier is already recorded.");
            }
            $rate = $bill->currency === $this->fx->baseCurrency() ? '1' : $this->fx->rateFor($bill->currency, $bill->bill_date);
            $bill->forceFill([
                'number' => $this->numbers->next('supplier_bill'), 'status' => BillStatus::Posted, 'exchange_rate' => $rate,
                'total_base' => Money::round(Money::mul($bill->total, $rate), 3), 'posted_at' => now(), 'posted_by' => auth()->id(),
            ])->save();

            if ($this->accounting()) {
                $taxBase = Money::round(Money::mul($bill->tax_total, $rate), 3);
                $netBase = Money::round(Money::sub($bill->total_base, $taxBase), 3);
                $lines = [];
                $remaining = $netBase;
                foreach ($bill->lines as $i => $l) {
                    $amt = $i === $bill->lines->count() - 1 ? $remaining : Money::round(Money::mul($l->amount, $rate), 3);
                    $remaining = Money::sub($remaining, $amt);
                    $lines[] = ['account' => $l->account_id, 'debit' => $amt, 'description' => $l->description];
                }
                if (Money::compare($taxBase, '0') > 0) {
                    $lines[] = ['account' => AccountKeys::account('vat_input'), 'debit' => $taxBase, 'description' => 'VAT '.$bill->number];
                }
                $lines[] = ['account' => AccountKeys::account('payables'), 'credit' => $bill->total_base, 'party' => $bill->supplier,
                    'description' => trim($bill->number.' '.$bill->supplier_reference)];
                $entry = $this->gateway->submit('supplier_bill', VoucherType::Purchase, $bill->bill_date, "Bill {$bill->number} – {$bill->supplier->name}", $lines, $bill, "supplier_bill:{$bill->id}");
                if ($entry instanceof \App\Domain\Accounting\Models\JournalEntry) {
                    $bill->forceFill(['journal_entry_id' => $entry->id])->save();
                }
            }
            $this->audit->log('payables.bill_posted', $bill, null, ['number' => $bill->number, 'total' => $bill->total, 'currency' => $bill->currency]);

            return $bill;
        });
    }

    public function voidBill(SupplierBill $bill, string $reason): SupplierBill
    {
        $this->can('suppliers.bills');
        if (trim($reason) === '') {
            throw new PayablesRuleViolation('A reason is required.');
        }

        return DB::transaction(function () use ($bill, $reason) {
            $bill = SupplierBill::lockForUpdate()->with('journalEntry')->findOrFail($bill->id);
            if (! $bill->status->isOpen()) {
                throw new PayablesRuleViolation('Only unpaid posted bills can be voided.');
            }
            if ($bill->allocations()->exists()) {
                throw new PayablesRuleViolation('Payments are allocated to this bill. Void those payments first.');
            }
            $bill->forceFill(['status' => BillStatus::Void, 'voided_at' => now(), 'void_reason' => mb_substr(trim($reason), 0, 255)])->save();
            if ($bill->journalEntry) {
                $this->posting->reverse($bill->journalEntry, now()->toDateString(), "Void {$bill->number}: {$reason}");
            } else {
                $this->gateway->cancel("supplier_bill:{$bill->id}", "Voided before verification: {$reason}");
            }
            $this->audit->log('payables.bill_voided', $bill, null, ['reason' => $reason]);

            return $bill;
        });
    }

    public function deleteDraft(SupplierBill $bill): void
    {
        $this->can('suppliers.bills');
        if ($bill->status !== BillStatus::Draft) {
            throw new PayablesRuleViolation('Only draft bills can be deleted.');
        }
        $bill->delete();
    }

    // ============================================================ payments

    /**
     * @param array{supplier_id:int, payment_date:string, account_id:int, currency?:string, amount:string, reference?:?string, notes?:?string} $data
     * @param list<array{bill_id:int, amount:string}> $allocations
     */
    public function recordPayment(array $data, array $allocations = []): SupplierPayment
    {
        $this->can('suppliers.payments');
        $supplier = Supplier::find($data['supplier_id'] ?? null) ?? throw new PayablesRuleViolation('Select a supplier.');
        $cash = Account::find($data['account_id'] ?? null);
        if (! $cash || ! in_array($cash->subtype, ['cash', 'bank'], true) || $cash->is_group || ! $cash->is_active) {
            throw new PayablesRuleViolation('Select the cash or bank account paid from.');
        }
        $currency = strtoupper($data['currency'] ?? $supplier->currency ?? $this->fx->baseCurrency());
        $amount = Money::round($data['amount'] ?? '0', 3);
        if (Money::compare($amount, '0') <= 0) {
            throw new PayablesRuleViolation('Amount must be greater than zero.');
        }
        $allocations = array_values(array_filter($allocations, fn ($a) => ! empty($a['bill_id']) && Money::compare($a['amount'] ?? '0', '0') > 0));
        if (Money::compare(Money::add('0', ...array_column($allocations, 'amount')), $amount) > 0) {
            throw new PayablesRuleViolation('Allocations cannot exceed the amount paid.');
        }

        return DB::transaction(function () use ($data, $supplier, $cash, $currency, $amount, $allocations) {
            $date = $data['payment_date'] ?? now()->toDateString();
            $rate = $currency === $this->fx->baseCurrency() ? '1' : $this->fx->rateFor($currency, $date);
            $payment = new SupplierPayment([
                'supplier_id' => $supplier->id, 'payment_date' => $date, 'account_id' => $cash->id, 'currency' => $currency,
                'amount' => $amount, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);
            $payment->forceFill([
                'number' => $this->numbers->next('supplier_payment'), 'exchange_rate' => $rate,
                'amount_base' => Money::round(Money::mul($amount, $rate), 3), 'status' => 'posted', 'created_by' => auth()->id(),
            ])->save();

            foreach ($allocations as $a) {
                $this->allocate($payment, (int) $a['bill_id'], (string) $a['amount'], $date);
            }

            if ($this->accounting()) {
                $entry = $this->gateway->submit('supplier_payment', VoucherType::Payment, $date, "Supplier payment {$payment->number} – {$supplier->name}", [
                    ['account' => AccountKeys::account('payables'), 'debit' => $payment->amount_base, 'party' => $supplier, 'description' => $payment->number],
                    ['account' => $cash, 'credit' => $payment->amount_base, 'description' => $payment->reference ?? $payment->number],
                ], $payment, "supplier_payment:{$payment->id}");
                if ($entry instanceof \App\Domain\Accounting\Models\JournalEntry) {
                    $payment->forceFill(['journal_entry_id' => $entry->id])->save();
                }
            }
            $this->audit->log('payables.payment_recorded', $payment, null, ['number' => $payment->number, 'amount' => $amount, 'currency' => $currency]);

            return $payment->load('allocations');
        });
    }

    /** Apply an existing payment's unallocated value (supplier advance) to a bill. */
    public function allocateExisting(SupplierPayment $payment, SupplierBill $bill, string $amount): SupplierPaymentAllocation
    {
        $this->can('suppliers.payments');

        return DB::transaction(function () use ($payment, $bill, $amount) {
            $payment = SupplierPayment::lockForUpdate()->findOrFail($payment->id);
            if ($payment->isVoid()) {
                throw new PayablesRuleViolation('This payment is void.');
            }
            if (Money::compare($amount, $payment->load('allocations')->unallocated()) > 0) {
                throw new PayablesRuleViolation('Amount exceeds the unallocated balance of this payment.');
            }

            return $this->allocate($payment, $bill->id, $amount, now()->toDateString());
        });
    }

    public function voidPayment(SupplierPayment $payment, string $reason): SupplierPayment
    {
        $this->can('suppliers.payments');
        if (trim($reason) === '') {
            throw new PayablesRuleViolation('A reason is required.');
        }

        return DB::transaction(function () use ($payment, $reason) {
            $payment = SupplierPayment::lockForUpdate()->with('journalEntry')->findOrFail($payment->id);
            if ($payment->isVoid()) {
                throw new PayablesRuleViolation('This payment is already void.');
            }
            $billIds = $payment->allocations()->pluck('supplier_bill_id')->all();
            $payment->allocations()->delete();
            $payment->forceFill(['status' => 'void', 'voided_at' => now(), 'void_reason' => mb_substr(trim($reason), 0, 255)])->save();
            if ($payment->journalEntry) {
                $this->posting->reverse($payment->journalEntry, now()->toDateString(), "Void {$payment->number}: {$reason}");
            } else {
                $this->gateway->cancel("supplier_payment:{$payment->id}", "Voided before verification: {$reason}");
            }
            foreach (SupplierBill::whereIn('id', $billIds)->get() as $bill) {
                $this->refreshStatus($bill);
            }
            $this->audit->log('payables.payment_voided', $payment, null, ['reason' => $reason]);

            return $payment;
        });
    }

    /** Open bills of a supplier in a currency, as "id => label". */
    public function openBills(?int $supplierId, ?string $currency): array
    {
        if (! $supplierId) {
            return [];
        }

        return SupplierBill::where('supplier_id', $supplierId)->when($currency, fn ($q) => $q->where('currency', $currency))
            ->whereIn('status', [BillStatus::Posted, BillStatus::PartiallyPaid])->with('allocations')->orderBy('due_date')->get()
            ->mapWithKeys(fn ($b) => [$b->id => "{$b->number} · {$b->supplier_reference} · due {$b->due_date->format('d M')} · outstanding {$b->outstanding()}"])->all();
    }

    // ============================================================ internals

    private function allocate(SupplierPayment $payment, int $billId, string $amount, string $date): SupplierPaymentAllocation
    {
        $bill = SupplierBill::lockForUpdate()->with('allocations')->find($billId) ?? throw new PayablesRuleViolation('Bill not found.');
        $amount = Money::round($amount, 3);
        if ($bill->supplier_id !== $payment->supplier_id || $bill->currency !== $payment->currency) {
            throw new PayablesRuleViolation("{$bill->displayNumber()} belongs to another supplier or currency.");
        }
        if (! $bill->status->isOpen()) {
            throw new PayablesRuleViolation("{$bill->displayNumber()} is not open for payment.");
        }
        if (Money::compare($amount, $bill->outstanding()) > 0) {
            throw new PayablesRuleViolation("{$bill->number}: amount exceeds the outstanding {$bill->outstanding()}.");
        }
        $alloc = SupplierPaymentAllocation::create([
            'supplier_payment_id' => $payment->id, 'supplier_bill_id' => $bill->id, 'amount' => $amount, 'allocated_on' => $date,
        ]);
        $this->refreshStatus($bill);

        return $alloc;
    }

    private function refreshStatus(SupplierBill $bill): void
    {
        $bill->load('allocations');
        if ($bill->status === BillStatus::Void || $bill->status === BillStatus::Draft) {
            return;
        }
        $paid = $bill->paid();
        $bill->status = match (true) {
            Money::compare($paid, $bill->total) >= 0 => BillStatus::Paid,
            Money::compare($paid, '0') > 0 => BillStatus::PartiallyPaid,
            default => BillStatus::Posted,
        };
        $bill->save();
    }

    private function accounting(): bool
    {
        return $this->modules->enabled(Module::Accounting);
    }

    private function can(string $ability): void
    {
        if (! auth()->user()?->can($ability)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
