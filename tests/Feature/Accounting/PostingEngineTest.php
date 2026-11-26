<?php

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\ChartProvisioner;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountingPeriod;
use App\Domain\Accounting\Models\FiscalYear;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Accounting\Services\JournalVoucherService;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Accounting\Services\PeriodService;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

function acctTenant(): Tenant
{
    Carbon::setTestNow('2026-06-15 10:00:00');
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($tenant);

    return $tenant->refresh();
}

function acc(string $code): Account
{
    return Account::where('code', $code)->firstOrFail();
}

beforeEach(function () {
    $this->tenant = acctTenant();
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->actingAs($this->accountant);
    actingInTenant($this->tenant);
    $this->posting = app(PostingService::class);
    $this->ledger = app(LedgerService::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('setup', function () {
    it('provisions the chart, mappings and the current fiscal year with 12 periods, idempotently', function () {
        expect(Account::count())->toBe(count(ChartProvisioner::CHART))
            ->and(acc('1110')->name)->toBe('Cash in hand')
            ->and(acc('1110')->parent->code)->toBe('1100')
            ->and(AccountKeys::account('receivables')->code)->toBe('1200')
            ->and(AccountKeys::account('sales.flight')->code)->toBe('4100');

        $year = FiscalYear::first();
        expect($year->name)->toBe('FY 2026')->and($year->periods)->toHaveCount(12)
            ->and($year->periods->first()->name)->toBe('Jan 2026')->and($year->periods->last()->end_date->toDateString())->toBe('2026-12-31');

        app(TenantProvisioner::class)->provision($this->tenant);
        expect(Account::count())->toBe(count(ChartProvisioner::CHART))->and(FiscalYear::count())->toBe(1);
    });

    it('guards the chart of accounts', function () {
        expect(fn () => Account::create(['code' => '1999', 'name' => 'Bad', 'type' => 'expense', 'parent_id' => acc('1000')->id]))
            ->toThrow(LogicException::class, 'same type');
        expect(fn () => Account::create(['code' => '1998', 'name' => 'Bad', 'type' => 'asset', 'parent_id' => acc('1110')->id]))
            ->toThrow(LogicException::class, 'group');
        expect(fn () => acc('1110')->delete())->toThrow(LogicException::class);

        $custom = Account::create(['code' => '1130', 'name' => 'Bank Muscat USD', 'type' => 'asset', 'subtype' => 'bank', 'parent_id' => acc('1100')->id, 'currency' => 'USD']);
        $this->posting->post(VoucherType::Journal, '2026-06-01', 'test', [['account' => $custom, 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]);
        expect(fn () => $custom->fresh()->update(['code' => '1131']))->toThrow(LogicException::class, 'postings');
        $custom->fresh()->update(['name' => 'Bank Muscat (USD)']); // renaming is fine
    });
});

describe('posting rules', function () {
    it('posts a balanced entry with a numbered voucher, party tag and audit', function () {
        $customer = Customer::factory()->create();
        $e = $this->posting->post(VoucherType::Sales, '2026-06-10', 'Invoice INV-00001', [
            ['account' => acc('1200'), 'debit' => '117.250', 'party' => $customer],
            ['account' => acc('4100'), 'credit' => '112'],
            ['account' => acc('2300'), 'credit' => '5.25'],
        ]);

        expect($e->number)->toBe('SV-00001')->and($e->total)->toBe('117.250')->and($e->lines)->toHaveCount(3)
            ->and($e->period->name)->toBe('Jun 2026')
            ->and($e->load('lines.party')->lines->first()->party->is($customer))->toBeTrue()
            ->and(\App\Domain\Audit\Models\AuditLog::where('action', 'accounting.posted')->exists())->toBeTrue();
    });

    it('rejects unbalanced, one-sided, negative and zero lines', function () {
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '10'], ['account' => acc('3100'), 'credit' => '9.999']]))
            ->toThrow(PostingRejected::class, 'does not balance');
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '10']]))
            ->toThrow(PostingRejected::class, 'two lines');
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '10', 'credit' => '10'], ['account' => acc('3100'), 'credit' => '0']]))
            ->toThrow(PostingRejected::class, 'either a debit or a credit');
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '-5'], ['account' => acc('3100'), 'credit' => '-5']]))
            ->toThrow(PostingRejected::class, 'negative');
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', ' ', [['account' => acc('1110'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]))
            ->toThrow(PostingRejected::class, 'narration');
        expect(JournalEntry::count())->toBe(0);
    });

    it('rejects group, inactive and other-tenant accounts', function () {
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1100'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]))
            ->toThrow(PostingRejected::class, 'group');

        acc('6170')->update(['is_active' => false]);
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('6170'), 'debit' => '1'], ['account' => acc('1110'), 'credit' => '1']]))
            ->toThrow(PostingRejected::class, 'inactive');

        $foreignId = acc('1110')->id;
        actingInTenant(acctTenant());
        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => $foreignId, 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]))
            ->toThrow(PostingRejected::class, 'not found');
    });

    it('is idempotent: the same key never posts twice', function () {
        $lines = [['account' => acc('1110'), 'debit' => '50'], ['account' => acc('3100'), 'credit' => '50']];
        $a = $this->posting->post(VoucherType::Journal, '2026-06-10', 'Capital', $lines, idempotencyKey: 'capital:1');
        $b = $this->posting->post(VoucherType::Journal, '2026-06-10', 'Capital', $lines, idempotencyKey: 'capital:1');

        expect($b->id)->toBe($a->id)->and(JournalEntry::count())->toBe(1)->and($this->ledger->balance(acc('1110')))->toBe('50.000');
    });

    it('keeps entries and lines immutable', function () {
        $e = $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]);

        expect(fn () => $e->update(['narration' => 'changed']))->toThrow(LogicException::class);
        expect(fn () => $e->delete())->toThrow(LogicException::class);
        expect(fn () => $e->lines->first()->update(['debit' => '2']))->toThrow(LogicException::class);
        expect(fn () => JournalLine::first()->delete())->toThrow(LogicException::class);
    });
});

describe('reversal', function () {
    it('reverses an entry exactly once, netting the ledger to zero', function () {
        $e = $this->posting->post(VoucherType::Journal, '2026-06-10', 'Rent', [['account' => acc('6100'), 'debit' => '300'], ['account' => acc('1120'), 'credit' => '300']]);
        $r = app(JournalVoucherService::class)->reverse($e, '2026-06-12', 'Posted to wrong month');

        expect($r->number)->toBe('REV-00001')->and($r->reversal_of_id)->toBe($e->id)->and($e->fresh()->reversed_by_id)->toBe($r->id)
            ->and($r->lines->first()->credit)->toBe('300.000')
            ->and($this->ledger->balance(acc('6100')))->toBe('0.000');

        expect(fn () => app(JournalVoucherService::class)->reverse($e->fresh(), '2026-06-12', 'again'))->toThrow(PostingRejected::class, 'already been reversed');
        expect(fn () => app(JournalVoucherService::class)->reverse($r, '2026-06-12', 'x'))->toThrow(PostingRejected::class);
    });
});

describe('periods', function () {
    it('refuses postings in locked periods and dates without a period', function () {
        $june = AccountingPeriod::where('name', 'Jun 2026')->first();
        app(PeriodService::class)->lock($june);
        $lines = [['account' => acc('1110'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']];

        expect(fn () => $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', $lines))->toThrow(PostingRejected::class, 'locked');
        expect(fn () => $this->posting->post(VoucherType::Journal, '2030-01-01', 'x', $lines))->toThrow(PostingRejected::class, 'No accounting period');

        expect(fn () => app(PeriodService::class)->unlock($june->fresh(), ''))->toThrow(PostingRejected::class, 'reason');
        app(PeriodService::class)->unlock($june->fresh(), 'Late supplier invoice');
        expect($this->posting->post(VoucherType::Journal, '2026-06-10', 'x', $lines)->exists)->toBeTrue();
    });

    it('requires the periods permission to lock', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Manager));
        actingInTenant($this->tenant);

        expect(fn () => app(PeriodService::class)->lock(AccountingPeriod::first()))->toThrow(AuthorizationException::class);
    });

    it('rejects overlapping fiscal years', function () {
        expect(fn () => app(PeriodService::class)->createYear(Carbon::parse('2026-07-01')))->toThrow(PostingRejected::class, 'overlaps');
        expect(app(PeriodService::class)->createYear(Carbon::parse('2027-01-01'))->name)->toBe('FY 2027');
    });
});

describe('ledgers and trial balance', function () {
    it('derives account ledgers with opening and running balances', function () {
        $this->posting->post(VoucherType::Journal, '2026-05-02', 'Capital', [['account' => acc('1120'), 'debit' => '1000'], ['account' => acc('3100'), 'credit' => '1000']]);
        $this->posting->post(VoucherType::Payment, '2026-06-03', 'Rent', [['account' => acc('6100'), 'debit' => '300'], ['account' => acc('1120'), 'credit' => '300']]);
        $this->posting->post(VoucherType::Receipt, '2026-06-20', 'Cash sale', [['account' => acc('1120'), 'debit' => '120.5'], ['account' => acc('4300'), 'credit' => '120.5']]);

        $l = $this->ledger->accountLedger(acc('1120'), '2026-06-01', '2026-06-30');
        expect($l['opening'])->toBe('1000.000')->and(array_column($l['lines'], 'balance'))->toBe(['700.000', '820.500'])
            ->and($l['closing'])->toBe('820.500')->and($l['debit_total'])->toBe('120.500')->and($l['credit_total'])->toBe('300.000');

        expect($this->ledger->balance(acc('3100')))->toBe('1000.000'); // credit-normal shown positive
    });

    it('always produces a balanced trial balance', function () {
        $this->posting->post(VoucherType::Journal, '2026-06-01', 'Capital', [['account' => acc('1120'), 'debit' => '5000'], ['account' => acc('3100'), 'credit' => '5000']]);
        $this->posting->post(VoucherType::Sales, '2026-06-05', 'Sale', [['account' => acc('1200'), 'debit' => '105'], ['account' => acc('4100'), 'credit' => '100'], ['account' => acc('2300'), 'credit' => '5']]);
        $this->posting->post(VoucherType::Purchase, '2026-06-05', 'Cost', [['account' => acc('5100'), 'debit' => '80'], ['account' => acc('2100'), 'credit' => '80']]);

        $tb = $this->ledger->trialBalance('2026-06-30');
        expect($tb['debit_total'])->toBe($tb['credit_total'])->and($tb['debit_total'])->toBe('5185.000')
            ->and(collect($tb['rows'])->firstWhere(fn ($r) => $r['account']->code === '2300')['credit'])->toBe('5.000');
    });

    it('computes customer sub-ledger balances from tagged lines', function () {
        $c = Customer::factory()->create();
        $this->posting->post(VoucherType::Sales, '2026-06-05', 'Sale', [['account' => acc('1200'), 'debit' => '200', 'party' => $c], ['account' => acc('4100'), 'credit' => '200']]);
        $this->posting->post(VoucherType::Receipt, '2026-06-06', 'Receipt', [['account' => acc('1110'), 'debit' => '150'], ['account' => acc('1200'), 'credit' => '150', 'party' => $c]]);

        expect($this->ledger->partyBalance($c))->toBe('50.000');
    });
});

describe('opening balances and year end', function () {
    it('posts opening balances, balancing the difference to opening equity, once per year', function () {
        $svc = app(JournalVoucherService::class);
        $year = FiscalYear::first();
        $e = $svc->postOpeningBalances($year, [
            ['account_id' => acc('1120')->id, 'debit' => '4000'],
            ['account_id' => acc('1110')->id, 'debit' => '250'],
            ['account_id' => acc('2100')->id, 'credit' => '1250'],
        ]);

        expect($e->number)->toBe('OB-00001')->and($e->entry_date->toDateString())->toBe('2026-01-01')
            ->and($this->ledger->balance(acc('3900')))->toBe('3000.000');
        expect(fn () => $svc->postOpeningBalances($year, [['account_id' => acc('1110')->id, 'debit' => '1']]))->toThrow(PostingRejected::class, 'already posted');

        $svc->reverse($e, '2026-01-01', 'Correct figures');
        expect($svc->postOpeningBalances($year, [['account_id' => acc('1120')->id, 'debit' => '4100'], ['account_id' => acc('3100')->id, 'credit' => '4100']])->exists)->toBeTrue();
    });

    it('closes the year to retained earnings and opens the next year', function () {
        $p = $this->posting;
        $p->post(VoucherType::Sales, '2026-03-01', 'Sales', [['account' => acc('1120'), 'debit' => '1000'], ['account' => acc('4100'), 'credit' => '1000']]);
        $p->post(VoucherType::Purchase, '2026-03-02', 'Costs', [['account' => acc('5100'), 'debit' => '700'], ['account' => acc('1120'), 'credit' => '700']]);
        $p->post(VoucherType::Payment, '2026-04-01', 'Rent', [['account' => acc('6100'), 'debit' => '100'], ['account' => acc('1120'), 'credit' => '100']]);

        $year = FiscalYear::first();
        $closing = app(JournalVoucherService::class)->closeYear($year);

        expect($closing->number)->toBe('YC-00001')
            ->and($this->ledger->balance(acc('3200')))->toBe('200.000')
            ->and($this->ledger->balance(acc('4100'), '2026-12-31'))->toBe('0.000')
            ->and($this->ledger->balance(acc('6100'), '2026-12-31'))->toBe('0.000')
            ->and($year->fresh()->status)->toBe('closed')
            ->and(AccountingPeriod::where('fiscal_year_id', $year->id)->where('status', '!=', 'closed')->count())->toBe(0)
            ->and(FiscalYear::where('name', 'FY 2027')->exists())->toBeTrue();

        expect(fn () => $p->post(VoucherType::Journal, '2026-11-01', 'late', [['account' => acc('1110'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]))
            ->toThrow(PostingRejected::class, 'closed');
        expect(fn () => app(PeriodService::class)->unlock(AccountingPeriod::where('name', 'Nov 2026')->first(), 'try'))->toThrow(PostingRejected::class);
        expect(fn () => app(JournalVoucherService::class)->closeYear($year->fresh()))->toThrow(PostingRejected::class, 'already closed');
    });
});

describe('permissions and isolation', function () {
    it('requires accounting.journal for manual vouchers and blocks booking staff', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
        actingInTenant($this->tenant);

        expect(fn () => app(JournalVoucherService::class)->postManual('2026-06-10', 'x', [['account_id' => acc('1110')->id, 'debit' => '1'], ['account_id' => acc('3100')->id, 'credit' => '1']]))
            ->toThrow(AuthorizationException::class);
    });

    it('isolates journals and numbering per tenant', function () {
        $e = $this->posting->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']]);
        actingInTenant(acctTenant());

        expect(JournalEntry::find($e->id))->toBeNull()->and(JournalLine::count())->toBe(0)
            ->and(app(PostingService::class)->post(VoucherType::Journal, '2026-06-10', 'x', [['account' => acc('1110'), 'debit' => '1'], ['account' => acc('3100'), 'credit' => '1']])->number)->toBe('JV-00001');
    });
});
