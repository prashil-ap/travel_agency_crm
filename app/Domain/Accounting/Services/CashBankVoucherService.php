<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Direct cash/bank vouchers (accounting.cash):
 *   receipt  Dr cash/bank      Cr other account(s)
 *   payment  Dr other account  Cr cash/bank
 *   contra   Dr cash/bank      Cr cash/bank   (deposits, withdrawals, bank-to-bank transfers)
 * Customer receipts against invoices go through Billing; these vouchers cover everything else
 * (owner drawings, petty cash top-ups, bank charges, transfers...).
 */
class CashBankVoucherService
{
    public function __construct(private PostingService $posting, private PostingGateway $gateway) {}

    /** @param list<array{account_id:int, amount:string, description?:?string, party?:?string}> $splits */
    public function receipt(int $cashBankAccountId, string $date, string $narration, array $splits): JournalEntry|PostingRequest
    {
        $this->authorize();
        $cash = $this->cashBank($cashBankAccountId);
        [$lines, $total] = $this->splits($splits, 'credit', $cash);

        return $this->gateway->submit('cash_receipt', VoucherType::Receipt, $date, $narration, [
            ['account' => $cash, 'debit' => $total, 'description' => $narration], ...$lines,
        ]);
    }

    public function payment(int $cashBankAccountId, string $date, string $narration, array $splits): JournalEntry|PostingRequest
    {
        $this->authorize();
        $cash = $this->cashBank($cashBankAccountId);
        [$lines, $total] = $this->splits($splits, 'debit', $cash);

        return $this->gateway->submit('cash_payment', VoucherType::Payment, $date, $narration, [
            ...$lines, ['account' => $cash, 'credit' => $total, 'description' => $narration],
        ]);
    }

    public function contra(int $fromAccountId, int $toAccountId, string $amount, string $date, string $narration): JournalEntry|PostingRequest
    {
        $this->authorize();
        $from = $this->cashBank($fromAccountId);
        $to = $this->cashBank($toAccountId);
        if ($from->id === $to->id) {
            throw new PostingRejected('Choose two different cash/bank accounts.');
        }
        $amount = Money::round($amount, 3);
        if (Money::compare($amount, '0') <= 0) {
            throw new PostingRejected('Amount must be greater than zero.');
        }

        return $this->gateway->submit('contra', VoucherType::Contra, $date, $narration, [
            ['account' => $to, 'debit' => $amount, 'description' => "From {$from->name}"],
            ['account' => $from, 'credit' => $amount, 'description' => "To {$to->name}"],
        ]);
    }

    private function cashBank(int $id): Account
    {
        $a = Account::find($id);
        if (! $a || ! in_array($a->subtype, ['cash', 'bank'], true) || $a->is_group) {
            throw new PostingRejected('Select a cash or bank account.');
        }

        return $a;
    }

    /** @return array{0: list<array>, 1: string} */
    private function splits(array $splits, string $side, Account $cash): array
    {
        $splits = array_values(array_filter($splits, fn ($s) => ! empty($s['account_id']) || ! empty($s['amount'])));
        if (! $splits) {
            throw new PostingRejected('Add at least one line.');
        }

        $lines = [];
        $total = '0';
        foreach ($splits as $i => $s) {
            $n = $i + 1;
            $amount = Money::round($s['amount'] ?? '0', 3);
            if (Money::compare($amount, '0') <= 0) {
                throw new PostingRejected("Line {$n}: amount must be greater than zero.");
            }
            if ((int) ($s['account_id'] ?? 0) === $cash->id) {
                throw new PostingRejected("Line {$n}: use a Contra voucher to move money between cash/bank accounts.");
            }
            $total = Money::add($total, $amount);
            $lines[] = [
                'account' => (int) $s['account_id'], $side => $amount,
                'description' => $s['description'] ?? null, 'party' => $this->party($s['party'] ?? null),
            ];
        }

        return [$lines, Money::round($total, 3)];
    }

    private function party(?string $value): Customer|Supplier|null
    {
        if (! $value) {
            return null;
        }
        [$kind, $id] = array_pad(explode(':', $value, 2), 2, null);

        return match ($kind) {
            'customer' => Customer::withTrashed()->find($id),
            'supplier' => Supplier::withTrashed()->find($id),
            default => null,
        } ?? throw new PostingRejected('Invalid customer/supplier.');
    }

    private function authorize(): void
    {
        if (! auth()->user()?->can('accounting.cash')) {
            throw new AuthorizationException('You are not allowed to record cash or bank vouchers.');
        }
    }
}
