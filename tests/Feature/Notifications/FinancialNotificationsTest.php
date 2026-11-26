<?php

use App\Domain\Accounting\Models\Account;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Dashboard\AgencyDashboard;
use App\Domain\Modules\Module;
use App\Domain\Notifications\FinancialAlerts;
use App\Domain\Notifications\TenantNotifier;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Parties\Services\CreditProfileService;
use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Payables\Services\PayablesService;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Models\User;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->plan = $plan;
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->staff = staffWithRole($this->tenant, SystemRole::BookingStaff);
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->cashier = staffWithRole($this->tenant, SystemRole::Cashier);
    actingInTenant($this->tenant);
    $this->billing = app(BillingService::class);
    $this->customer = Customer::factory()->create();
});

function nTitles(User $user): array
{
    return $user->notifications()->get()->map(fn ($n) => $n->data['title'])->all();
}

function nInvoice(Customer $c, string $price, ?string $override = null): SalesDocument
{
    $b = app(BillingService::class);

    return $b->issue($b->createDraft(DocumentType::Invoice, ['customer_id' => $c->id], [['description' => 'Service', 'quantity' => 1, 'unit_price' => $price]]), $override);
}

it('tells verifiers (not the creator) about entries awaiting verification, once', function () {
    $second = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->actingAs($this->accountant);
    nInvoice($this->customer, '50');

    expect(nTitles($second))->toContain('Awaiting verification: Invoice')
        ->and(nTitles($this->accountant))->not->toContain('Awaiting verification: Invoice')
        ->and(nTitles($this->staff))->toBe([]);

    $req = \App\Domain\Accounting\Models\PostingRequest::first();
    app(FinancialAlerts::class)->pendingVerification($req); // retry → no duplicate
    expect($second->notifications()->count())->toBe(1);
});

it('alerts on credit purchases, the 80% threshold and the limit', function () {
    postWithoutVerification($this->tenant);
    $this->customer->forceFill(['credit_enabled' => true, 'credit_limit' => '100', 'payment_terms_days' => 30])->save();
    $this->actingAs($this->accountant);

    nInvoice($this->customer, '50');
    expect(nTitles($this->accountant))->toContain("New credit purchase: {$this->customer->name}")
        ->and(collect(nTitles($this->accountant))->filter(fn ($t) => str_starts_with($t, 'Credit ')))->toHaveCount(0);

    nInvoice($this->customer, '35');
    expect(nTitles($this->accountant))->toContain("Credit 85% used: {$this->customer->name}");

    nInvoice($this->customer, '20', 'Approved by GM');
    expect(nTitles($this->accountant))->toContain("Credit limit reached: {$this->customer->name}");
    expect(nTitles($this->staff))->toBe([]); // booking staff hold no credit permissions
});

it('alerts when a credit account is put on hold', function () {
    $this->actingAs($this->accountant);
    app(CreditProfileService::class)->hold($this->customer, CreditStatus::OnHold, 'Cheque bounced');
    $second = staffWithRole($this->tenant, SystemRole::Accountant);
    expect(nTitles($this->staff))->toContain("Credit account On hold: {$this->customer->name}");
});

it('runs scheduled checks for due-soon, overdue and supplier bills without duplicates', function () {
    postWithoutVerification($this->tenant);
    $this->actingAs($this->accountant);
    $soon = nInvoice($this->customer, '10');
    $late = nInvoice($this->customer, '20');
    SalesDocument::whereKey($soon->id)->update(['due_date' => now()->addDays(2)->toDateString()]);
    SalesDocument::whereKey($late->id)->update(['due_date' => now()->subDays(4)->toDateString()]);
    $p = app(PayablesService::class);
    $bill = $p->postBill($p->saveBill(['supplier_id' => Supplier::factory()->create()->id, 'bill_date' => now()->toDateString(), 'due_date' => now()->addDay()->toDateString()],
        [['account_id' => Account::where('code', '5100')->value('id'), 'amount' => '30']]));

    $this->artisan('notifications:financial-checks')->assertSuccessful();
    actingInTenant($this->tenant);
    $titles = nTitles($this->cashier);
    expect($titles)->toContain("Payment overdue: {$this->customer->name}")->toContain("Payment due soon: {$this->customer->name}");
    expect(collect(nTitles($this->accountant))->contains(fn ($t) => str_starts_with($t, 'Supplier payment due:')))->toBeTrue();

    $before = \Illuminate\Support\Facades\DB::table('notifications')->count();
    $this->artisan('notifications:financial-checks')->expectsOutputToContain('Sent 0');
    expect(\Illuminate\Support\Facades\DB::table('notifications')->count())->toBe($before);

    $link = $this->cashier->notifications()->get()->first(fn ($n) => str_starts_with($n->data['title'], 'Payment overdue'))->data['actions'][0]['url'];
    expect($link)->toContain("/app/{$this->tenant->slug}/invoices/{$late->id}");
});

it('keeps a user’s notifications separate per organisation', function () {
    $other = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($other, $this->plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($other);
    $other->users()->attach($this->accountant->id, ['is_active' => true]);

    app(TenantNotifier::class)->toUser($this->accountant, 'k1', 'For tenant A', 'x');
    actingInTenant($other);
    app(TenantNotifier::class)->toUser($this->accountant, 'k1', 'For tenant B', 'x');

    expect(nTitles($this->accountant))->toBe(['For tenant B']);
    actingInTenant($this->tenant);
    expect(nTitles($this->accountant))->toBe(['For tenant A'])->and($this->accountant->unreadNotifications()->count())->toBe(1);
});

it('adds pending verification, upcoming supplier payments and credit purchases to the dashboard', function () {
    $this->actingAs($this->staff);
    nInvoice($this->customer, '40');
    $admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    $this->actingAs($admin);
    $d = app(AgencyDashboard::class)->for($admin);
    expect($d['finance']['pending_verification'])->toBe(1)->and($d['finance'])->toHaveKeys(['upcoming_payments', 'credit_purchases_month']);

    actingInTenant($this->tenant);
    $this->get("/app/{$this->tenant->slug}")->assertOk()->assertSee('Pending verification')->assertSee('Upcoming supplier payments');
});
