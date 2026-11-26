<?php

namespace App\Domain\Notifications;

use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Services\CustomerCreditService;
use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\Customers\CustomerResource;
use App\Filament\App\Resources\Invoices\InvoiceResource;
use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use App\Filament\App\Resources\Verification\VerificationResource;
use Throwable;

/**
 * The financial notification events of the spec (section 20). Every alert has a stable dedupe key
 * so repeats (retries, the daily check) never notify twice. Alerts never block the business action
 * that triggered them: failures are reported and swallowed.
 */
class FinancialAlerts
{
    public const UTILISATION_WARNING = 80; // percent
    public const DUE_SOON_DAYS = 3;

    private const CREDIT_WATCHERS = ['credit.view', 'credit.manage_limits', 'accounting.verify'];

    public function __construct(private TenantNotifier $notifier, private TenantContext $context, private CustomerCreditService $credit) {}

    /**
     * Run an alert after the surrounding transaction commits (never for rolled-back work), inside
     * the tenant that was current when it was scheduled — by commit time the request or job may
     * already have left that tenant's context.
     */
    public static function afterCommit(callable $alert): void
    {
        $context = app(TenantContext::class);
        $tenant = $context->get();
        \Illuminate\Support\Facades\DB::afterCommit(function () use ($context, $tenant, $alert) {
            $tenant ? $context->run($tenant, fn () => $alert(app(self::class))) : $alert(app(self::class));
        });
    }

    /** New credit purchase, utilisation threshold and limit reached — after an invoice/debit note is issued. */
    public function afterCharge(SalesDocument $doc): void
    {
        $this->safely(function () use ($doc) {
            $customer = Customer::find($doc->customer_id);
            if (! $customer?->credit_enabled || ! $doc->type->isReceivable()) {
                return;
            }
            $url = $this->url(fn ($t) => CustomerResource::getUrl('view', ['record' => $customer], panel: 'app', tenant: $t));
            $this->notifier->toPermission(self::CREDIT_WATCHERS, "credit_purchase:{$doc->id}",
                "New credit purchase: {$customer->name}", "{$doc->number} for {$doc->currency} {$doc->total} was issued on credit.", $url);

            $s = $this->credit->summary($customer);
            if ($s['utilisation'] === null) {
                return;
            }
            // Dedupe per customer, level and exposure band, so a later climb alerts again but a re-run does not.
            if ($s['utilisation'] >= 100) {
                $this->notifier->toPermission(self::CREDIT_WATCHERS, "credit_limit:{$customer->id}:{$doc->id}",
                    "Credit limit reached: {$customer->name}", "Owed {$s['exposure']} of a {$s['limit']} limit ({$s['utilisation']}%). New invoices need an override.", $url, 'danger');
            } elseif ($s['utilisation'] >= self::UTILISATION_WARNING) {
                $this->notifier->toPermission(self::CREDIT_WATCHERS, "credit_threshold:{$customer->id}:".now()->toDateString(),
                    "Credit {$s['utilisation']}% used: {$customer->name}", "Owed {$s['exposure']} of a {$s['limit']} limit; {$s['available']} available.", $url, 'warning');
            }
        });
    }

    public function accountHold(Customer $customer, string $status, string $reason): void
    {
        $this->safely(fn () => $this->notifier->toPermission([...self::CREDIT_WATCHERS, 'invoices.create'],
            "credit_hold:{$customer->id}:".now()->format('YmdHis'),
            "Credit account {$status}: {$customer->name}", $reason,
            $this->url(fn ($t) => CustomerResource::getUrl('view', ['record' => $customer], panel: 'app', tenant: $t)), 'danger'));
    }

    public function pendingVerification(PostingRequest $request): void
    {
        $this->safely(fn () => $this->notifier->toPermission(['accounting.verify'], "verify:{$request->id}",
            "Awaiting verification: {$request->categoryLabel()}", $request->narration.' · '.$request->amount_base,
            $this->url(fn ($t) => VerificationResource::getUrl('view', ['record' => $request], panel: 'app', tenant: $t)),
            'warning', exceptUserId: $request->created_by));
    }

    /** Daily: customer invoices due soon / overdue and supplier bills due. @return int notifications sent */
    public function scheduledChecks(): int
    {
        $sent = 0;
        $today = now()->startOfDay();
        $soon = $today->copy()->addDays(self::DUE_SOON_DAYS);

        $open = SalesDocument::with('customer')->withAllocationTotals()->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid])->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $soon)->get();
        foreach ($open as $doc) {
            $url = $this->url(fn ($t) => InvoiceResource::getUrl('view', ['record' => $doc], panel: 'app', tenant: $t));
            $owed = "{$doc->currency} {$doc->outstanding()}";
            if ($doc->due_date->lt($today)) {
                $sent += $this->notifier->toPermission(['credit.view', 'invoices.view', 'receipts.create'], "overdue:{$doc->id}",
                    "Payment overdue: {$doc->customer->name}", "{$doc->number} was due {$doc->due_date->format('d M')}; {$owed} outstanding.", $url, 'danger');
            } else {
                $sent += $this->notifier->toPermission(['credit.view', 'invoices.view', 'receipts.create'], "due_soon:{$doc->id}",
                    "Payment due soon: {$doc->customer->name}", "{$doc->number} is due {$doc->due_date->format('d M')}; {$owed} outstanding.", $url);
            }
        }

        $bills = SupplierBill::with(['supplier', 'allocations'])->whereIn('status', [BillStatus::Posted, BillStatus::PartiallyPaid])
            ->whereDate('due_date', '<=', $soon)->get();
        foreach ($bills as $bill) {
            $late = $bill->due_date->lt($today);
            $sent += $this->notifier->toPermission(['suppliers.payments', 'accounting.verify'], ($late ? 'supplier_overdue:' : 'supplier_due:').$bill->id,
                ($late ? 'Supplier payment overdue: ' : 'Supplier payment due: ').$bill->supplier->name,
                "{$bill->number} ({$bill->supplier_reference}) due {$bill->due_date->format('d M')}; {$bill->currency} {$bill->outstanding()} to pay.",
                $this->url(fn ($t) => SupplierBillResource::getUrl('view', ['record' => $bill], panel: 'app', tenant: $t)), $late ? 'danger' : 'warning');
        }

        return $sent;
    }

    private function url(callable $make): ?string
    {
        try {
            return $make($this->context->getOrFail());
        } catch (Throwable) {
            return null;
        }
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
