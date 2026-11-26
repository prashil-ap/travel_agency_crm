<?php

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Expenses\Enums\ExpensePaymentStatus;
use App\Domain\Expenses\Enums\ExpenseStatus;
use App\Domain\Expenses\Exceptions\ExpenseRuleViolation;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Expenses\Models\RecurringExpense;
use App\Domain\Expenses\Services\ExpenseService;
use App\Domain\Expenses\Services\RecurringExpenseGenerator;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\Exceptions\SelfApprovalNotAllowed;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Resources\Expenses\Pages\CreateExpense;
use App\Filament\App\Resources\Expenses\Pages\ViewExpense;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->cashier = staffWithRole($this->tenant, SystemRole::Cashier);
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    actingInTenant($this->tenant);
    $this->svc = app(ExpenseService::class);
});

function expAcct(string $code): Account
{
    return Account::where('code', $code)->firstOrFail();
}

function expCat(string $code): int
{
    return ExpenseCategory::where('code', $code)->value('id');
}

function expBalance(string $code): string
{
    return app(LedgerService::class)->balance(expAcct($code));
}

function expDraft(array $over = []): Expense
{
    return app(ExpenseService::class)->saveDraft(array_merge([
        'expense_date' => now()->toDateString(), 'expense_category_id' => expCat('rent'), 'description' => 'Office rent November',
        'currency' => 'OMR', 'amount' => '350', 'payment_method' => 'bank', 'paid_from_account_id' => expAcct('1120')->id,
    ], $over));
}

it('provisions default categories mapped to ledger accounts', function () {
    expect(ExpenseCategory::where('is_group', true)->pluck('name')->all())
        ->toContain('Office expenses', 'Staff expenses', 'Travel operations', 'Banking', 'Other');
    expect(ExpenseCategory::where('code', 'rent')->first()->account->code)->toBe('6100')
        ->and(ExpenseCategory::where('code', 'bank_charges')->first()->account->code)->toBe('6150')
        ->and(ExpenseCategory::where('is_group', false)->whereNull('account_id')->count())->toBe(0);

    app(TenantProvisioner::class)->provision($this->tenant); // idempotent
    actingInTenant($this->tenant);
    expect(ExpenseCategory::where('code', 'rent')->count())->toBe(1);
});

it('runs draft → submit → approve and posts Dr expense / Cr bank once', function () {
    $this->actingAs($this->cashier);
    $e = expDraft();
    expect($e->status)->toBe(ExpenseStatus::Draft)->and($e->number)->toBeNull()->and(JournalEntry::count())->toBe(0);

    $e = $this->svc->submit($e);
    expect($e->number)->toBe('EXP-00001')->and($e->status)->toBe(ExpenseStatus::PendingVerification);

    $this->actingAs($this->accountant);
    $e = $this->svc->approve($e);
    expect($e->status)->toBe(ExpenseStatus::Approved)->and($e->payment_status)->toBe(ExpensePaymentStatus::Paid)
        ->and(expBalance('6100'))->toBe('350.000')->and(expBalance('1120'))->toBe('-350.000');

    $entry = $e->journalEntry;
    expect($entry->idempotency_key)->toBe("expense:{$e->id}");
    expect(fn () => $this->svc->approve($e))->toThrow(ExpenseRuleViolation::class);
    expect(JournalEntry::count())->toBe(1);
});

it('splits VAT to input tax and books credit purchases to the supplier payable', function () {
    $this->actingAs($this->cashier);
    $supplier = Supplier::factory()->create();
    $vat = TaxRate::where('rate', '5')->firstOrFail();
    $e = $this->svc->submit(expDraft([
        'expense_category_id' => expCat('internet'), 'amount' => '100', 'tax_rate_id' => $vat->id,
        'payment_method' => 'credit', 'supplier_id' => $supplier->id, 'paid_from_account_id' => null,
    ]));
    expect($e->tax_amount)->toBe('5.000')->and($e->total)->toBe('105.000');

    $this->actingAs($this->accountant);
    $e = $this->svc->approve($e);
    expect(expBalance('6120'))->toBe('100.000')->and(expBalance('1300'))->toBe('5.000')
        ->and(expBalance('2100'))->toBe('105.000')->and($e->payment_status)->toBe(ExpensePaymentStatus::Unpaid);
    expect($e->journalEntry->lines()->where('account_id', expAcct('2100')->id)->value('party_id'))->toBe($supplier->id);

    $this->svc->recordPayment($e, expAcct('1110')->id, '60', now()->toDateString());
    expect($e->fresh()->payment_status)->toBe(ExpensePaymentStatus::PartiallyPaid)->and($e->fresh()->balanceDue())->toBe('45.000');
    expect(fn () => $this->svc->recordPayment($e, expAcct('1110')->id, '50', now()->toDateString()))->toThrow(ExpenseRuleViolation::class);
    $this->svc->recordPayment($e, expAcct('1110')->id, '45', now()->toDateString());
    expect($e->fresh()->payment_status)->toBe(ExpensePaymentStatus::Paid)->and(expBalance('2100'))->toBe('0.000')
        ->and(expBalance('1110'))->toBe('-105.000');
});

it('posts partial payments: paid part from cash, rest to accrued expenses when no supplier', function () {
    $this->actingAs($this->cashier);
    $e = $this->svc->submit(expDraft(['amount' => '200', 'payment_method' => 'partial', 'paid_at_entry' => '80', 'paid_from_account_id' => expAcct('1110')->id]));
    $this->actingAs($this->accountant);
    $e = $this->svc->approve($e);

    expect(expBalance('1110'))->toBe('-80.000')->and(expBalance('2500'))->toBe('120.000')
        ->and($e->payment_status)->toBe(ExpensePaymentStatus::PartiallyPaid);
    expect(fn () => expDraft(['payment_method' => 'partial', 'paid_at_entry' => '350']))->toThrow(ExpenseRuleViolation::class);
});

it('converts foreign currency expenses to base using the exchange rate', function () {
    $this->actingAs($this->accountant);
    app(\App\Domain\MasterData\Services\ExchangeRateService::class)->setRate('USD', '0.385', now()->subDay());
    $this->actingAs($this->cashier);
    $e = $this->svc->submit(expDraft(['expense_category_id' => expCat('software'), 'currency' => 'USD', 'amount' => '49.99']));
    expect($e->total_base)->toBe('19.246');

    $this->actingAs($this->accountant);
    $this->svc->approve($e);
    expect(expBalance('6160'))->toBe('19.246');
});

it('enforces separation of duties, permissions and the edit lock', function () {
    $this->actingAs($this->accountant);
    $own = $this->svc->submit(expDraft());
    expect(fn () => $this->svc->approve($own))->toThrow(SelfApprovalNotAllowed::class);

    $this->actingAs($this->cashier);
    $e = $this->svc->submit(expDraft());
    expect(fn () => $this->svc->approve($e))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->svc->saveDraft(['amount' => '1'] + $e->toArray(), $e))->toThrow(ExpenseRuleViolation::class);

    $e->amount = '1';
    expect(fn () => $e->save())->toThrow(LogicException::class);
    expect(fn () => $e->fresh()->delete())->toThrow(LogicException::class);
});

it('rejects with a reason, allows correction and resubmission with the same number', function () {
    $this->actingAs($this->cashier);
    $e = $this->svc->submit(expDraft());
    $this->actingAs($this->accountant);
    expect(fn () => $this->svc->reject($e, ' '))->toThrow(ExpenseRuleViolation::class);
    $e = $this->svc->reject($e, 'Attach the landlord invoice');
    expect($e->status)->toBe(ExpenseStatus::Rejected)->and($e->balanceDue())->toBe('0.000');

    $this->actingAs($this->cashier);
    $e = $this->svc->saveDraft(['amount' => '340', 'expense_date' => now()->toDateString(), 'expense_category_id' => expCat('rent'),
        'description' => 'Office rent', 'currency' => 'OMR', 'payment_method' => 'bank', 'paid_from_account_id' => expAcct('1120')->id], $e);
    $e = $this->svc->submit($e);
    expect($e->number)->toBe('EXP-00001')->and($e->total)->toBe('340.000')->and($e->rejection_reason)->toBeNull();
});

it('voids an approved expense by reversal, keeping the original', function () {
    $this->actingAs($this->cashier);
    $e = $this->svc->submit(expDraft());
    $this->actingAs($this->accountant);
    $e = $this->svc->void($this->svc->approve($e), 'Duplicate bill');

    expect($e->status)->toBe(ExpenseStatus::Void)->and(JournalEntry::count())->toBe(2)
        ->and(expBalance('6100'))->toBe('0.000')->and($e->journalEntry->fresh()->isReversed())->toBeTrue();
});

it('generates recurring drafts once per period, catching up and never posting', function () {
    $this->actingAs($this->accountant);
    $schedule = RecurringExpense::create([
        'name' => 'Office rent', 'expense_category_id' => expCat('rent'), 'currency' => 'OMR', 'amount' => '350',
        'payment_method' => 'bank', 'paid_from_account_id' => expAcct('1120')->id, 'frequency' => 'monthly',
        'day_of_month' => 31, 'start_date' => '2026-08-31', 'end_date' => '2026-11-30',
    ]);
    auth()->logout();

    $gen = app(RecurringExpenseGenerator::class);
    expect($gen->runForCurrentTenant(CarbonImmutable::parse('2026-10-05')))->toBe(2); // Aug 31, Sep 30
    expect($gen->runForCurrentTenant(CarbonImmutable::parse('2026-10-05')))->toBe(0);
    expect($gen->runForCurrentTenant(CarbonImmutable::parse('2026-12-20')))->toBe(2); // Oct 31, Nov 30

    $periods = Expense::orderBy('recurring_period')->pluck('recurring_period')->map->toDateString()->all();
    expect($periods)->toBe(['2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30'])
        ->and(Expense::where('status', '!=', 'draft')->count())->toBe(0)
        ->and(JournalEntry::count())->toBe(0)
        ->and(Expense::first()->created_by)->toBe($this->accountant->id);

    expect($gen->runForCurrentTenant(CarbonImmutable::parse('2027-03-01')))->toBe(0);
    expect($schedule->fresh()->is_active)->toBeFalse();
});

it('creates, submits and approves from the screens', function () {
    $this->actingAs($this->cashier);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);

    $this->get("/app/{$this->tenant->slug}/expenses")->assertOk();
    actingInTenant($this->tenant);

    Livewire::test(CreateExpense::class)->fillForm([
        'expense_date' => now()->toDateString(), 'expense_category_id' => expCat('electricity'), 'description' => 'Electricity bill',
        'currency' => 'OMR', 'amount' => '42.5', 'payment_method' => 'cash', 'paid_from_account_id' => expAcct('1110')->id,
    ])->call('create')->assertHasNoFormErrors();
    $e = Expense::firstOrFail();

    Livewire::test(ViewExpense::class, ['record' => $e->id])
        ->assertActionHidden('approve')->callAction('submit');
    expect($e->fresh()->status)->toBe(ExpenseStatus::PendingVerification);

    $this->actingAs($this->accountant);
    Livewire::test(ViewExpense::class, ['record' => $e->id])->callAction('approve');
    expect($e->fresh()->status)->toBe(ExpenseStatus::Approved)->and(expBalance('6120'))->toBe('42.500');

    $this->get("/app/{$this->tenant->slug}/expense-categories")->assertOk();
    actingInTenant($this->tenant);
    $this->get("/app/{$this->tenant->slug}/recurring-expenses")->assertOk();
});

it('isolates expenses between tenants and hides screens when the module is off', function () {
    $this->actingAs($this->cashier);
    $e = expDraft();

    $other = Tenant::factory()->create();
    app(TenantProvisioner::class)->provision($other);
    actingInTenant($other);
    expect(Expense::find($e->id))->toBeNull();

    actingInTenant($this->tenant);
    app(\App\Domain\Modules\ModuleAccess::class)->disable($this->tenant, Module::Expenses);
    $this->get("/app/{$this->tenant->slug}/expenses")->assertForbidden();
});
