<?php

namespace App\Domain\Parties\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Exceptions\CreditLimitExceeded;
use App\Domain\Parties\Models\Customer;
use App\Domain\Shared\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Customer credit exposure and limit enforcement (base currency).
 *
 * exposure = outstanding invoices/debit notes − unapplied receipts − unapplied credit notes
 * available = limit − exposure (credit customers only)
 *
 * assertCanCharge() must be called inside the issuing transaction AFTER locking the customer row,
 * so two simultaneous invoices cannot both pass against the same remaining credit.
 */
class CustomerCreditService
{
    public function __construct(private AuditLogger $audit) {}

    /** @return array{limit:string, exposure:string, available:?string, utilisation:?int, overdue:string, enabled:bool, status:CreditStatus} */
    public function summary(Customer $customer): array
    {
        $exposure = $this->exposure($customer);
        $limit = Money::round($customer->credit_limit ?? '0', 3);
        $enabled = (bool) $customer->credit_enabled;

        return [
            'limit' => $limit,
            'exposure' => $exposure,
            'available' => $enabled ? Money::round(Money::sub($limit, $exposure), 3) : null,
            'utilisation' => $enabled && Money::compare($limit, '0') > 0
                ? (int) round((float) bcdiv(bcmul($exposure, '100', 3), $limit, 3)) : null,
            'overdue' => $this->overdue($customer),
            'enabled' => $enabled,
            'status' => $customer->credit_status ?? CreditStatus::Active,
        ];
    }

    /** Three aggregate queries, whatever the number of documents (no per-document lookups). */
    public function exposure(Customer $customer): string
    {
        $owed = SalesDocument::sumOpenBase($this->openDocuments($customer));

        $receiptMorph = addslashes((new Receipt)->getMorphClass());
        $unappliedReceipts = (string) Receipt::where('customer_id', $customer->id)->where('status', 'issued')->toBase()
            ->selectRaw("COALESCE(SUM((receipts.amount - (SELECT COALESCE(SUM(a.amount), 0) FROM document_allocations a WHERE a.allocatable_type = '{$receiptMorph}' AND a.allocatable_id = receipts.id)) * receipts.exchange_rate), 0) AS s")
            ->value('s');

        $unappliedCredits = SalesDocument::sumOpenBase(SalesDocument::where('customer_id', $customer->id)->where('type', DocumentType::CreditNote)
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid]), applied: true);

        return Money::round(Money::sub(Money::sub($owed, $unappliedReceipts), $unappliedCredits), 3);
    }

    public function overdue(Customer $customer): string
    {
        return SalesDocument::sumOpenBase($this->openDocuments($customer)->whereDate('due_date', '<', now()->toDateString()));
    }

    /**
     * Validate a new charge (base amount) for the locked customer. Returns the override reason
     * actually applied (null when no override was needed).
     *
     * @throws CreditLimitExceeded|AuthorizationException
     */
    public function assertCanCharge(Customer $customer, string $amountBase, ?SalesDocument $doc = null, ?string $overrideReason = null): ?string
    {
        $status = $customer->credit_status ?? CreditStatus::Active;
        $problem = null;

        if ($status === CreditStatus::Blocked) {
            throw new CreditLimitExceeded("{$customer->name}'s account is blocked: ".($customer->credit_hold_reason ?: 'no reason given').'. Release it before billing.');
        }
        if ($status === CreditStatus::OnHold) {
            $problem = "{$customer->name}'s account is on hold: ".($customer->credit_hold_reason ?: 'no reason given').'.';
        } elseif ($customer->credit_enabled) {
            $exposure = $this->exposure($customer);
            $after = Money::add($exposure, $amountBase);
            if (Money::compare($after, $customer->credit_limit) > 0) {
                $available = Money::round(Money::sub($customer->credit_limit, $exposure), 3);
                $problem = "This exceeds {$customer->name}'s credit limit (limit {$customer->credit_limit}, available {$available}, this document {$amountBase}).";
            }
        }

        if ($problem === null) {
            return null;
        }
        $overrideReason = trim((string) $overrideReason);
        if ($overrideReason === '') {
            throw new CreditLimitExceeded($problem.' An authorised user can override it with a reason.');
        }
        if (! auth()->user()?->can('credit.override_limit')) {
            throw new AuthorizationException('You are not allowed to override credit limits.');
        }

        $this->audit->log('credit.override', $customer, null, [
            'reason' => $overrideReason, 'problem' => $problem, 'amount_base' => $amountBase,
            'document_id' => $doc?->id, 'credit_limit' => $customer->credit_limit, 'credit_status' => $status->value,
        ]);
        // Overrides are also queued for an accountant's review (no posting; approve = acknowledged).
        app(\App\Domain\Accounting\Services\PostingGateway::class)->submitReview(
            'credit_override', "Credit override for {$customer->name}: {$overrideReason}. {$problem}", $doc ?? $customer, $amountBase,
            $doc ? "credit_override:{$doc->id}" : null,
        );

        return $overrideReason;
    }

    private function openDocuments(Customer $customer)
    {
        return SalesDocument::where('customer_id', $customer->id)
            ->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid]);
    }
}
