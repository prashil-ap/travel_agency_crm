<?php

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Accounting\Services\AccountingSettings;
use App\Domain\Accounting\Services\JournalVoucherService;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Accounting\Services\PostingGateway;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Parties\Services\AgeingService;
use App\Domain\Payables\Services\PayablesService;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\Exceptions\SelfApprovalNotAllowed;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Pages\AccountingSettingsPage;
use App\Filament\App\Resources\Verification\Pages\ViewVerification;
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
    $this->staff = staffWithRole($this->tenant, SystemRole::BookingStaff);
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->second = staffWithRole($this->tenant, SystemRole::Accountant);
    actingInTenant($this->tenant);
    $this->gateway = app(PostingGateway::class);
    $this->billing = app(BillingService::class);
    $this->customer = Customer::factory()->create();
});

function vBal(string $code): string
{
    return app(LedgerService::class)->balance(Account::where('code', $code)->firstOrFail());
}

function vInvoice(Customer $c, string $price = '100'): SalesDocument
{
    $b = app(BillingService::class);

    return $b->issue($b->createDraft(DocumentType::Invoice, ['customer_id' => $c->id], [['description' => 'Visa service', 'quantity' => 1, 'unit_price' => $price]]));
}

it('holds a staff invoice for verification and posts it only when an accountant approves', function () {
    $this->actingAs($this->staff);
    $inv = vInvoice($this->customer);

    $req = PostingRequest::firstOrFail();
    expect($req->status)->toBe('pending')->and($req->category)->toBe('invoice')->and($req->amount_base)->toBe('100.000')
        ->and($req->created_by)->toBe($this->staff->id)->and(JournalEntry::count())->toBe(0)->and($inv->fresh()->journal_entry_id)->toBeNull();

    expect(fn () => $this->gateway->approve($req))->toThrow(AuthorizationException::class); // staff cannot verify

    $this->actingAs($this->accountant);
    $this->gateway->approve($req);
    expect($req->fresh()->status)->toBe('approved')->and($req->fresh()->verified_by)->toBe($this->accountant->id)
        ->and(vBal('1200'))->toBe('100.000')->and($inv->fresh()->journal_entry_id)->toBe($req->fresh()->journal_entry_id)
        ->and($inv->fresh()->financially_posted_at)->not->toBeNull();
    expect(fn () => $this->gateway->approve($req->fresh()))->toThrow(PostingRejected::class, 'already');
    expect(AuditLog::whereIn('action', ['verification.submitted', 'verification.approved'])->count())->toBe(2);
});

it('forbids self-approval and requires a reason to reject, posting nothing', function () {
    $this->actingAs($this->accountant);
    vInvoice($this->customer);
    $req = PostingRequest::firstOrFail();
    expect(fn () => $this->gateway->approve($req))->toThrow(SelfApprovalNotAllowed::class)
        ->and(fn () => $this->gateway->reject($req, 'no'))->toThrow(SelfApprovalNotAllowed::class);

    $this->actingAs($this->second);
    expect(fn () => $this->gateway->reject($req, '  '))->toThrow(PostingRejected::class, 'reason');
    $this->gateway->reject($req, 'Wrong customer');
    expect($req->fresh()->status)->toBe('rejected')->and($req->fresh()->rejection_reason)->toBe('Wrong customer')->and(JournalEntry::count())->toBe(0);
    expect(fn () => $req->fresh()->delete())->toThrow(LogicException::class);
});

it('withdraws the pending request when the document is voided before verification', function () {
    $this->actingAs($this->accountant);
    $inv = vInvoice($this->customer);
    $this->billing->void($inv, 'Duplicate');

    $req = PostingRequest::firstOrFail();
    expect($req->status)->toBe('cancelled')->and($req->cancel_reason)->toContain('Duplicate');
    $this->actingAs($this->second);
    expect(fn () => $this->gateway->approve($req))->toThrow(PostingRejected::class);
    expect(JournalEntry::count())->toBe(0);
});

it('routes receipts, supplier bills and payments through verification with parties intact', function () {
    $this->actingAs($this->accountant);
    $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '40', 'method' => 'cash']);
    $supplier = Supplier::factory()->create();
    $p = app(PayablesService::class);
    $bill = $p->postBill($p->saveBill(['supplier_id' => $supplier->id, 'bill_date' => now()->toDateString()], [['account_id' => Account::where('code', '5200')->value('id'), 'amount' => '70']]));
    $p->recordPayment(['supplier_id' => $supplier->id, 'account_id' => Account::where('code', '1120')->value('id'), 'amount' => '70'], [['bill_id' => $bill->id, 'amount' => '70']]);

    expect(PostingRequest::pluck('category')->all())->toBe(['receipt', 'supplier_bill', 'supplier_payment'])->and(JournalEntry::count())->toBe(0);
    expect($bill->fresh()->status->value)->toBe('paid'); // operational settlement does not wait for the books

    $this->actingAs($this->second);
    PostingRequest::all()->each(fn ($r) => $this->gateway->approve($r));
    expect(vBal('1110'))->toBe('40.000')->and(vBal('1200'))->toBe('-40.000')->and(vBal('2100'))->toBe('0.000')->and(vBal('5200'))->toBe('70.000');
    expect($bill->fresh()->journal_entry_id)->not->toBeNull();
    $payLine = JournalEntry::where('voucher_type', 'payment')->firstOrFail()->lines()->where('account_id', Account::where('code', '2100')->value('id'))->first();
    expect($payLine->party_id)->toBe($supplier->id);
});

it('validates manual vouchers on submission and needs a second accountant to post them', function () {
    $this->actingAs($this->accountant);
    $jv = app(JournalVoucherService::class);
    expect(fn () => $jv->postManual(now()->toDateString(), 'Bad', [
        ['account_id' => Account::where('code', '1120')->value('id'), 'debit' => '10'], ['account_id' => Account::where('code', '3100')->value('id'), 'credit' => '9'],
    ]))->toThrow(PostingRejected::class);
    expect(PostingRequest::count())->toBe(0);

    $req = $jv->postManual(now()->toDateString(), 'Capital', [
        ['account_id' => Account::where('code', '1120')->value('id'), 'debit' => '500'], ['account_id' => Account::where('code', '3100')->value('id'), 'credit' => '500'],
    ]);
    expect($req)->toBeInstanceOf(PostingRequest::class)->and($req->category)->toBe('journal');

    $this->actingAs($this->second);
    $this->gateway->approve($req);
    $entry = $req->fresh()->journalEntry;
    expect($entry->number)->toBe('JV-00001')->and($entry->posted_by)->toBe($this->second->id)->and(vBal('1120'))->toBe('500.000');
});

it('queues credit overrides for review without posting', function () {
    $this->customer->forceFill(['credit_enabled' => true, 'credit_limit' => '50', 'payment_terms_days' => 30])->save();
    $this->actingAs($this->accountant);
    $b = $this->billing;
    $b->issue($b->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'Tour', 'quantity' => 1, 'unit_price' => '80']]), 'Director approved');

    $review = PostingRequest::where('category', 'credit_override')->firstOrFail();
    expect($review->isReviewOnly())->toBeTrue()->and($review->narration)->toContain('Director approved');
    $this->actingAs($this->second);
    $this->gateway->approve($review);
    expect($review->fresh()->status)->toBe('approved')->and($review->fresh()->journal_entry_id)->toBeNull();
});

it('posts immediately when the organisation turns verification off', function () {
    app(AccountingSettings::class)->update(['require_verification' => false]);
    $this->actingAs($this->staff);
    $inv = vInvoice($this->customer);
    expect(PostingRequest::count())->toBe(0)->and($inv->fresh()->journal_entry_id)->not->toBeNull();
});

it('ages by the default 7/15/30-day buckets and honours configured thresholds', function () {
    $this->actingAs($this->accountant);
    foreach ([[-3, '10'], [5, '20'], [10, '30'], [20, '40'], [45, '50']] as [$days, $price]) {
        $inv = vInvoice($this->customer, $price);
        SalesDocument::whereKey($inv->id)->update(['due_date' => now()->subDays($days)->toDateString()]);
    }
    expect(AgeingService::buckets())->toBe(['current' => 'Not due', 'b1' => '1–7 days', 'b2' => '8–15 days', 'b3' => '16–30 days', 'over' => 'Above 30 days']);
    expect(app(AgeingService::class)->customers()['totals'])->toMatchArray(['current' => '10.000', 'b1' => '20.000', 'b2' => '30.000', 'b3' => '40.000', 'over' => '50.000']);

    app(AccountingSettings::class)->update(['ageing_buckets' => [30, 60, 90]]);
    expect(app(AgeingService::class)->customers()['totals'])->toMatchArray(['b1' => '90.000', 'b2' => '50.000', 'over' => '0.000']);
    expect(fn () => app(AccountingSettings::class)->update(['ageing_buckets' => [15, 7]]))->toThrow(InvalidArgumentException::class);
});

it('serves the verification queue, approves from the screen and saves settings', function () {
    $this->actingAs($this->staff);
    vInvoice($this->customer);
    $req = PostingRequest::firstOrFail();

    $admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    $this->actingAs($admin);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);

    $this->get("/app/{$this->tenant->slug}/accounting/verification")->assertOk()->assertSee($this->customer->name);
    actingInTenant($this->tenant);
    $this->get("/app/{$this->tenant->slug}/accounting/verification/{$req->id}")->assertOk()->assertSee('Proposed entry');
    actingInTenant($this->tenant);

    Livewire::test(ViewVerification::class, ['record' => $req->id])->callAction('approve')->assertNotified('Approved');
    expect($req->fresh()->status)->toBe('approved');

    Livewire::test(AccountingSettingsPage::class)->fillForm(['require_verification' => false, 'b1' => 10, 'b2' => 20, 'b3' => 45])->call('save')->assertNotified('Settings saved');
    expect(app(AccountingSettings::class)->ageingBuckets())->toBe([10, 20, 45])->and(app(AccountingSettings::class)->requiresVerification())->toBeFalse();
});
