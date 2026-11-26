<?php

namespace App\Domain\Parties\Services;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Credit ageing by days past due, in base currency (outstanding × the document's own rate).
 * Customers: open invoices and debit notes. Suppliers: open bills and unpaid approved expenses.
 */
class AgeingService
{
    /**
     * Bucket key => label, from the organisation's thresholds (default 7/15/30 days overdue):
     * current "Not due", b1 "1–7 days", b2 "8–15 days", b3 "16–30 days", over "Above 30 days".
     */
    public static function buckets(): array
    {
        $out = ['current' => __('Not due')];
        $from = 1;
        foreach (app(\App\Domain\Accounting\Services\AccountingSettings::class)->ageingBuckets() as $i => $to) {
            $out['b'.($i + 1)] = __(':from–:to days', ['from' => $from, 'to' => $to]);
            $from = $to + 1;
        }
        $out['over'] = __('Above :days days', ['days' => $from - 1]);

        return $out;
    }

    /** Colour tone per bucket for the report. */
    public static function tone(string $key): ?string
    {
        return match ($key) {
            'current' => null, 'b1' => 'warning', 'over' => 'danger', default => 'warning',
        };
    }

    /** @return array{rows: list<array>, totals: array<string,string>} */
    public function customers(?string $asAt = null): array
    {
        $asAt = CarbonImmutable::parse($asAt ?? now());
        $items = SalesDocument::with(['customer', 'allocationsReceived'])
            ->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid])
            ->whereDate('issue_date', '<=', $asAt)->get()
            ->map(fn ($d) => ['party' => $d->customer, 'due' => $d->due_date ?? $d->issue_date, 'amount' => Money::mul($d->outstanding(), $d->exchange_rate)]);

        return $this->bucket($items, $asAt);
    }

    /** @return array{rows: list<array>, totals: array<string,string>} */
    public function suppliers(?string $asAt = null): array
    {
        $asAt = CarbonImmutable::parse($asAt ?? now());
        $bills = SupplierBill::with(['supplier', 'allocations'])->whereIn('status', [BillStatus::Posted, BillStatus::PartiallyPaid])
            ->whereDate('bill_date', '<=', $asAt)->get()
            ->map(fn ($b) => ['party' => $b->supplier, 'due' => $b->due_date, 'amount' => Money::mul($b->outstanding(), $b->exchange_rate)]);
        $expenses = Expense::with(['supplier', 'payments'])->where('status', ExpenseStatus::Approved)->whereNotNull('supplier_id')
            ->where('payment_status', '!=', 'paid')->whereDate('expense_date', '<=', $asAt)->get()
            ->map(fn ($e) => ['party' => $e->supplier, 'due' => $e->expense_date->copy()->addDays((int) $e->supplier?->payment_terms_days), 'amount' => Money::mul($e->balanceDue(), $e->exchange_rate)]);

        return $this->bucket($bills->concat($expenses), $asAt);
    }

    private function bucket($items, CarbonImmutable $asAt): array
    {
        $thresholds = app(\App\Domain\Accounting\Services\AccountingSettings::class)->ageingBuckets();
        $empty = array_fill_keys([...array_keys(self::buckets()), 'total'], '0');
        $rows = [];
        foreach ($items as $i) {
            if (Money::compare($i['amount'], '0') <= 0 || ! $i['party']) {
                continue;
            }
            $days = (int) CarbonImmutable::parse($i['due'])->startOfDay()->diffInDays($asAt->startOfDay(), false);
            $key = 'over';
            if ($days <= 0) {
                $key = 'current';
            } else {
                foreach ($thresholds as $n => $limit) {
                    if ($days <= $limit) {
                        $key = 'b'.($n + 1);
                        break;
                    }
                }
            }
            $id = $i['party']->id;
            $rows[$id] ??= ['id' => $id, 'name' => $i['party']->name, 'code' => $i['party']->code] + $empty;
            $rows[$id][$key] = Money::add($rows[$id][$key], $i['amount']);
            $rows[$id]['total'] = Money::add($rows[$id]['total'], $i['amount']);
        }

        $totals = $empty;
        foreach ($rows as &$r) {
            foreach (array_keys($empty) as $k) {
                $r[$k] = Money::round($r[$k], 3);
                $totals[$k] = Money::add($totals[$k], $r[$k]);
            }
        }
        unset($r);
        usort($rows, fn ($a, $b) => Money::compare($b['total'], $a['total']));

        return ['rows' => array_values($rows), 'totals' => array_map(fn ($v) => Money::round($v, 3), $totals)];
    }
}
