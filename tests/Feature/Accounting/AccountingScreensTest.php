<?php

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountingPeriod;
use App\Domain\Accounting\Models\FiscalYear;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Pages\AccountLedgerPage;
use App\Filament\App\Pages\AccountMappingsPage;
use App\Filament\App\Pages\TrialBalancePage;
use App\Filament\App\Resources\FiscalYears\Pages\ViewFiscalYear;
use App\Filament\App\Resources\FiscalYears\RelationManagers\PeriodsRelationManager;
use App\Filament\App\Resources\JournalEntries\Pages\CreateJournalEntry;
use App\Filament\App\Resources\JournalEntries\Pages\ViewJournalEntry;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);

    $this->actingAs($this->accountant);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    postWithoutVerification($this->tenant);
});

function code(string $c): int
{
    return Account::where('code', $c)->value('id');
}

it('opens every accounting screen', function (string $path) {
    $this->get("/app/{$this->tenant->slug}/{$path}")->assertOk();
})->with(['accounting/accounts', 'accounting/journals', 'accounting/journals/create', 'accounting/trial-balance', 'accounting/ledger', 'accounting/fiscal-years', 'accounting/mappings']);

it('posts a manual journal voucher from the form and rejects unbalanced ones', function () {
    Livewire::test(CreateJournalEntry::class)
        ->fillForm(['entry_date' => now()->toDateString(), 'narration' => 'Owner capital introduced', 'lines' => [
            ['account_id' => code('1120'), 'debit' => '2500', 'credit' => null],
            ['account_id' => code('3100'), 'debit' => null, 'credit' => '2500'],
        ]])
        ->call('create')->assertHasNoFormErrors();
    expect(JournalEntry::first()->number)->toBe('JV-00001');

    Livewire::test(CreateJournalEntry::class)
        ->fillForm(['entry_date' => now()->toDateString(), 'narration' => 'Bad', 'lines' => [
            ['account_id' => code('1120'), 'debit' => '10'], ['account_id' => code('3100'), 'credit' => '9'],
        ]])
        ->call('create')->assertNotified('Not posted');
    expect(JournalEntry::count())->toBe(1);
});

it('reverses a voucher from its page', function () {
    $e = app(PostingService::class)->post(VoucherType::Journal, now(), 'Test', [['account' => code('6130'), 'debit' => '20'], ['account' => code('1110'), 'credit' => '20']]);

    Livewire::test(ViewJournalEntry::class, ['record' => $e->id])
        ->callAction('reverse', data: ['date' => now()->toDateString(), 'reason' => 'Duplicate']);

    expect($e->fresh()->isReversed())->toBeTrue();
});

it('shows a balanced trial balance and an account ledger', function () {
    app(PostingService::class)->post(VoucherType::Journal, now(), 'Capital', [['account' => code('1120'), 'debit' => '1000'], ['account' => code('3100'), 'credit' => '1000']]);

    Livewire::test(TrialBalancePage::class)->assertSee('Balanced')->assertSee('1000.000');
    Livewire::test(AccountLedgerPage::class)->fillForm(['account_id' => code('1120'), 'from' => now()->startOfYear()->toDateString(), 'to' => now()->toDateString()])
        ->call('run')->assertSee('JV-00001')->assertSee('Capital');
});

it('locks a period and posts opening balances from the fiscal year page', function () {
    $year = FiscalYear::first();
    $period = AccountingPeriod::where('fiscal_year_id', $year->id)->orderBy('start_date')->first();

    Livewire::test(PeriodsRelationManager::class, ['ownerRecord' => $year, 'pageClass' => ViewFiscalYear::class])
        ->callTableAction('lock', $period);
    expect($period->fresh()->status)->toBe('locked');

    Livewire::test(PeriodsRelationManager::class, ['ownerRecord' => $year, 'pageClass' => ViewFiscalYear::class])
        ->callTableAction('unlock', $period, data: ['reason' => 'Opening balances']);

    Livewire::test(ViewFiscalYear::class, ['record' => $year->id])
        ->callAction('openingBalances', data: ['lines' => [['account_id' => code('1120'), 'debit' => '800', 'credit' => null, 'party' => null]]]);

    expect(JournalEntry::where('voucher_type', 'opening')->count())->toBe(1);
});

it('changes account mappings', function () {
    $alt = Account::create(['code' => '4101', 'name' => 'Ticket sales – corporate', 'type' => 'income', 'parent_id' => Account::where('code', '4000')->value('id')]);

    Livewire::test(AccountMappingsPage::class)->fillForm(['map.sales__flight' => $alt->id])->call('save')->assertNotified('Mappings saved');

    expect(AccountKeys::account('sales.flight')->code)->toBe('4101');
});

it('hides accounting when the module is off and blocks booking staff', function () {
    $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff))->get("/app/{$this->tenant->slug}/accounting/journals")->assertForbidden();
    $this->actingAs(staffWithRole($this->tenant, SystemRole::Manager))->get("/app/{$this->tenant->slug}/accounting/journals")->assertOk();

    actingInTenant($this->tenant);
    app(ModuleAccess::class)->disable($this->tenant, Module::Credit);
    app(ModuleAccess::class)->disable($this->tenant, Module::AdvancedReports);
    app(ModuleAccess::class)->disable($this->tenant, Module::Accounting);
    $this->actingAs($this->accountant)->get("/app/{$this->tenant->slug}/accounting/trial-balance")->assertForbidden();
});
