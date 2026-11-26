<?php

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Expenses\Services\ExpenseService;
use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Exceptions\CreditLimitExceeded;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Parties\Services\AgeingService;
use App\Domain\Parties\Services\CustomerCreditService;
use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Exceptions\PayablesRuleViolation;
use App\Domain\Payables\Services\PayablesService;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Resources\Invoices\Pages\ViewInvoice;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create(['country_code' => 'OM']);
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->staff = staffWithRole($this->tenant, SystemRole::BookingStaff);
    postWithoutVerification($this->tenant);
    $this->actingAs($this->accountant);
    $this->billing = app(BillingService::class);
    $this->customer = Customer::factory()->create();
});

function crAcct(string $code): Account
{
    return Account::where('code', $code)->firstOrFail();
}

function crBal(string $code): string
{
    return app(LedgerService::class)->balance(crAcct($code));
}

function crInvoice(Customer $customer, string $price, array $extra = [], ?string $override = null): SalesDocument
{
    $billing = app(BillingService::class);
    $doc = $billing->createDraft(DocumentType::Invoice, ['customer_id' => $customer->id, 'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(10)->toDateString()],
        [array_merge(['description' => 'Service', 'quantity' => 1, 'unit_price' => $price], $extra)]);

    return $billing->issue($doc, $override);
}

function crCredit(Customer $customer, string $limit, CreditStatus $status = CreditStatus::Active): Customer
{
    $customer->forceFill(['credit_enabled' => true, 'credit_limit' => $limit, 'payment_terms_days' => 30, 'credit_status' => $status, 'credit_hold_reason' => $status === CreditStatus::Active ? null : 'Overdue'])->save();

    return $customer->refresh();
}

describe('receivables posting', function () {
    it('posts invoices to receivables by service category with VAT, receipts to cash, voids by reversal', function () {
        $visa = ServiceCategory::where('code', 'visa')->value('id');
        $vat = TaxRate::where('code', 'VAT5')->value('id');
        $inv = crInvoice($this->customer, '200', ['service_category_id' => $visa, 'tax_rate_id' => $vat]);

        expect($inv->journalEntry->idempotency_key)->toBe("sales_document:{$inv->id}")
            ->and(crBal('1200'))->toBe('210.000')->and(crBal('4210'))->toBe('200.000')->and(crBal('2300'))->toBe('10.000');
        expect($inv->journalEntry->lines()->where('account_id', crAcct('1200')->id)->value('party_id'))->toBe($this->customer->id);

        $r = $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '150', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '150']]);
        expect(crBal('1110'))->toBe('150.000')->and(crBal('1200'))->toBe('60.000');

        $this->billing->voidReceipt($r, 'Counterfeit note');
        expect(crBal('1110'))->toBe('0.000')->and(crBal('1200'))->toBe('210.000')->and($r->fresh()->journalEntry->isReversed())->toBeTrue();

        $this->billing->void($inv->fresh(), 'Wrong customer');
        expect(crBal('1200'))->toBe('0.000')->and(crBal('4210'))->toBe('0.000');
    });

    it('posts credit notes as the mirror image and receipts by card to the bank', function () {
        $inv = crInvoice($this->customer, '100');
        $cn = $this->billing->issue($this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id, 'related_document_id' => $inv->id],
            [['description' => 'Discount', 'quantity' => 1, 'unit_price' => '30']]));
        expect(crBal('1200'))->toBe('70.000')->and(crBal('4900'))->toBe('70.000')->and($cn->journalEntry)->not->toBeNull();

        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '70', 'method' => 'card'], [['document_id' => $inv->id, 'amount' => '70']]);
        expect(crBal('1120'))->toBe('70.000')->and(crBal('1200'))->toBe('0.000');
    });

    it('does not post when the Accounting module is off', function () {
        foreach ([Module::Credit, Module::AdvancedReports, Module::Accounting] as $m) {
            app(ModuleAccess::class)->disable($this->tenant, $m);
        }
        $inv = crInvoice($this->customer, '100');
        expect($inv->journal_entry_id)->toBeNull()->and(JournalEntry::count())->toBe(0);
    });
});

describe('customer credit limits', function () {
    it('computes exposure net of unapplied receipts and credit notes', function () {
        crCredit($this->customer, '500');
        $inv = crInvoice($this->customer, '300');
        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '120', 'method' => 'cash']); // on account
        $s = app(CustomerCreditService::class)->summary($this->customer->refresh());

        expect($s['exposure'])->toBe('180.000')->and($s['available'])->toBe('320.000')->and($s['utilisation'])->toBe(36);
    });

    it('blocks invoices beyond the limit unless an authorised user overrides with a reason', function () {
        crCredit($this->customer, '500');
        crInvoice($this->customer, '400');

        $this->actingAs($this->staff);
        expect(fn () => crInvoice($this->customer, '200'))->toThrow(CreditLimitExceeded::class, 'credit limit');
        expect(fn () => crInvoice($this->customer, '200', [], 'VIP'))->toThrow(AuthorizationException::class);
        expect(SalesDocument::whereNotNull('number')->count())->toBe(1);

        $this->actingAs($this->accountant);
        $inv = crInvoice($this->customer, '200', [], 'Corporate client, PO received');
        expect($inv->credit_override_reason)->toBe('Corporate client, PO received')->and($inv->credit_override_by)->toBe($this->accountant->id);
        expect(AuditLog::where('action', 'credit.override')->count())->toBe(1);

        crInvoice($this->customer, '0.5', [], 'Small top-up'); // still over: needs override again
        expect(AuditLog::where('action', 'credit.override')->count())->toBe(2);
    });

    it('treats holds as needing an override and blocked accounts as closed', function () {
        crCredit($this->customer, '1000', CreditStatus::OnHold);
        expect(fn () => crInvoice($this->customer, '10'))->toThrow(CreditLimitExceeded::class, 'on hold');
        expect(crInvoice($this->customer, '10', [], 'Approved by GM')->number)->not->toBeNull();

        crCredit($this->customer, '1000', CreditStatus::Blocked);
        expect(fn () => crInvoice($this->customer, '10', [], 'Please'))->toThrow(CreditLimitExceeded::class, 'blocked');
    });

    it('leaves cash customers without a credit account unrestricted', function () {
        expect(crInvoice($this->customer, '99999')->number)->not->toBeNull();
    });

    it('validates concurrent-style sequential charges against the remaining credit', function () {
        crCredit($this->customer, '100');
        crInvoice($this->customer, '60');
        expect(fn () => crInvoice($this->customer, '60'))->toThrow(CreditLimitExceeded::class);
        crInvoice($this->customer, '40');
        expect(app(CustomerCreditService::class)->summary($this->customer->refresh())['available'])->toBe('0.000');
    });
});

describe('supplier credit', function () {
    beforeEach(function () {
        $this->supplier = Supplier::factory()->create(['payment_terms_days' => 15]);
        $this->payables = app(PayablesService::class);
    });

    it('posts bills to the supplier payable and settles them partially and across bills', function () {
        $vat = TaxRate::where('code', 'VAT5')->value('id');
        $b1 = $this->payables->postBill($this->payables->saveBill(
            ['supplier_id' => $this->supplier->id, 'supplier_reference' => 'INV-77', 'bill_date' => now()->toDateString()],
            [['account_id' => crAcct('5200')->id, 'description' => 'Hotel block', 'amount' => '400', 'tax_rate_id' => $vat]],
        ));
        expect($b1->number)->toBe('BILL-00001')->and($b1->due_date->toDateString())->toBe(now()->addDays(15)->toDateString())
            ->and(crBal('5200'))->toBe('400.000')->and(crBal('1300'))->toBe('20.000')->and(crBal('2100'))->toBe('420.000');

        $b2 = $this->payables->postBill($this->payables->saveBill(
            ['supplier_id' => $this->supplier->id, 'supplier_reference' => 'INV-78', 'bill_date' => now()->toDateString()],
            [['account_id' => crAcct('5210')->id, 'amount' => '100']],
        ));

        $p = $this->payables->recordPayment(['supplier_id' => $this->supplier->id, 'payment_date' => now()->toDateString(), 'account_id' => crAcct('1120')->id, 'amount' => '500'],
            [['bill_id' => $b1->id, 'amount' => '420'], ['bill_id' => $b2->id, 'amount' => '50']]);
        expect($b1->fresh()->status)->toBe(BillStatus::Paid)->and($b2->fresh()->status)->toBe(BillStatus::PartiallyPaid)
            ->and($p->unallocated())->toBe('30.000')->and(crBal('2100'))->toBe('20.000')->and(crBal('1120'))->toBe('-500.000');

        $this->payables->allocateExisting($p->fresh(), $b2->fresh(), '30');
        expect($b2->fresh()->load('allocations')->outstanding())->toBe('20.000');

        expect(fn () => $this->payables->voidBill($b2->fresh(), 'x'))->toThrow(PayablesRuleViolation::class, 'Void those payments');
        $this->payables->voidPayment($p->fresh(), 'Wrong account');
        expect($b1->fresh()->status)->toBe(BillStatus::Posted)->and(crBal('2100'))->toBe('520.000');
        $this->payables->voidBill($b2->fresh(), 'Duplicate');
        expect(crBal('2100'))->toBe('420.000');
    });

    it('rejects duplicate supplier invoice numbers, over-allocation and edits after posting', function () {
        $data = ['supplier_id' => $this->supplier->id, 'supplier_reference' => 'X1', 'bill_date' => now()->toDateString()];
        $b = $this->payables->postBill($this->payables->saveBill($data, [['account_id' => crAcct('5100')->id, 'amount' => '50']]));
        $dup = $this->payables->saveBill($data, [['account_id' => crAcct('5100')->id, 'amount' => '50']]);
        expect(fn () => $this->payables->postBill($dup))->toThrow(PayablesRuleViolation::class, 'already recorded');
        expect(fn () => $this->payables->saveBill($data, [['account_id' => crAcct('1110')->id, 'amount' => '5']]))->toThrow(PayablesRuleViolation::class, 'cost, expense or asset');
        expect(fn () => $this->payables->recordPayment(['supplier_id' => $this->supplier->id, 'account_id' => crAcct('1110')->id, 'amount' => '60'], [['bill_id' => $b->id, 'amount' => '60']]))
            ->toThrow(PayablesRuleViolation::class, 'exceeds');
        expect(fn () => $this->payables->saveBill($data, [['account_id' => crAcct('5100')->id, 'amount' => '1']], $b))->toThrow(PayablesRuleViolation::class);

        $this->actingAs($this->staff);
        expect(fn () => $this->payables->saveBill($data, [['account_id' => crAcct('5100')->id, 'amount' => '1']]))->toThrow(AuthorizationException::class);
    });
});

it('ages receivables and payables into buckets, including unpaid credit expenses', function () {
    $doc = fn ($days, $price) => tap(crInvoice($this->customer, $price), fn ($d) => SalesDocument::whereKey($d->id)->update(['due_date' => now()->subDays($days)->toDateString()]));
    $doc(-5, '10'); $doc(10, '20'); $doc(45, '30'); $doc(75, '40'); $doc(200, '50');

    $c = app(AgeingService::class)->customers();
    expect($c['rows'])->toHaveCount(1)
        ->and($c['totals'])->toMatchArray(['current' => '10.000', 'b1' => '0.000', 'b2' => '20.000', 'b3' => '0.000', 'over' => '120.000', 'total' => '150.000']);

    $supplier = Supplier::factory()->create(['payment_terms_days' => 0]);
    $payables = app(PayablesService::class);
    $bill = $payables->postBill($payables->saveBill(['supplier_id' => $supplier->id, 'bill_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(35)->toDateString()],
        [['account_id' => crAcct('5100')->id, 'amount' => '80']]));

    $cashier = staffWithRole($this->tenant, SystemRole::Cashier);
    $this->actingAs($cashier);
    $e = app(ExpenseService::class)->submit(app(ExpenseService::class)->saveDraft([
        'expense_date' => now()->subDays(3)->toDateString(), 'expense_category_id' => ExpenseCategory::where('code', 'internet')->value('id'),
        'description' => 'Fibre', 'currency' => 'OMR', 'amount' => '25', 'payment_method' => 'credit', 'supplier_id' => $supplier->id,
    ]));
    $this->actingAs($this->accountant);
    app(ExpenseService::class)->approve($e);

    $s = app(AgeingService::class)->suppliers();
    expect($s['rows'][0]['name'])->toBe($supplier->name)
        ->and($s['totals'])->toMatchArray(['b1' => '25.000', 'over' => '80.000', 'total' => '105.000']);
});

it('serves the credit screens and issues with an override from the invoice page', function () {
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);
    crCredit($this->customer, '50');

    $draft = $this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'Tour', 'quantity' => 1, 'unit_price' => '80']]);
    Livewire::test(ViewInvoice::class, ['record' => $draft->id])->callAction('issue', data: [])->assertNotified('Not saved');
    expect($draft->fresh()->number)->toBeNull();
    Livewire::test(ViewInvoice::class, ['record' => $draft->id])->callAction('issue', data: ['credit_override' => 'Prepaid by cheque tomorrow']);
    expect($draft->fresh()->number)->not->toBeNull();

    foreach (['supplier-bills', 'supplier-bills/create', 'supplier-payments', 'supplier-payments/create', 'credit/ageing', "customers/{$this->customer->id}"] as $path) {
        $this->get("/app/{$this->tenant->slug}/{$path}")->assertOk();
        actingInTenant($this->tenant);
    }
});
