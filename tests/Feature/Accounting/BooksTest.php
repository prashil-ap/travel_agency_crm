<?php

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\BooksService;
use App\Domain\Accounting\Services\CashBankVoucherService;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Pages\Books\BankBookPage;
use App\Filament\App\Pages\Books\CashBankEntryPage;
use App\Filament\App\Pages\Books\CashBookPage;
use App\Filament\App\Pages\Books\CustomerLedgerPage;
use App\Filament\App\Pages\Books\DayBookPage;
use App\Filament\App\Pages\Books\GeneralLedgerPage;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

function a(string $code): Account
{
    return Account::where('code', $code)->firstOrFail();
}

beforeEach(function () {
    Carbon::setTestNow('2026-06-30 12:00:00');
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

    $this->books = app(BooksService::class);
    $this->vouchers = app(CashBankVoucherService::class);
    $this->posting = app(PostingService::class);
    $this->customer = Customer::factory()->create();
    $this->supplier = Supplier::factory()->create();

    // Scenario: May opening via capital, June cash activity.
    $this->posting->post(VoucherType::Journal, '2026-05-01', 'Capital', [['account' => a('1110'), 'debit' => '500'], ['account' => a('1120'), 'debit' => '5000'], ['account' => a('3100'), 'credit' => '5500']]);
    $this->vouchers->receipt(a('1110')->id, '2026-06-02', 'Walk-in visa fee', [['account_id' => a('4210')->id, 'amount' => '35']]);
    $this->vouchers->payment(a('1110')->id, '2026-06-02', 'Stationery', [['account_id' => a('6130')->id, 'amount' => '12.500']]);
    $this->vouchers->contra(a('1110')->id, a('1120')->id, '300', '2026-06-03', 'Cash deposited');
    $this->vouchers->payment(a('1120')->id, '2026-06-05', 'June rent', [['account_id' => a('6100')->id, 'amount' => '450'], ['account_id' => a('6150')->id, 'amount' => '1.5', 'description' => 'Transfer fee']]);
});

afterEach(fn () => Carbon::setTestNow());

describe('cash and bank vouchers', function () {
    it('posts receipts, split payments and transfers with their own numbering', function () {
        expect(\App\Domain\Accounting\Models\JournalEntry::orderBy('id')->pluck('number')->all())->toBe(['JV-00001', 'RV-00001', 'PAY-00001', 'CV-00001', 'PAY-00002']);
        expect(app(LedgerService::class)->balance(a('1110')))->toBe('222.500')   // 500 + 35 - 12.5 - 300
            ->and(app(LedgerService::class)->balance(a('1120')))->toBe('4848.500'); // 5000 + 300 - 451.5
    });

    it('validates cash/bank vouchers', function () {
        expect(fn () => $this->vouchers->receipt(a('4100')->id, '2026-06-10', 'x', [['account_id' => a('3100')->id, 'amount' => '1']]))->toThrow(PostingRejected::class, 'cash or bank');
        expect(fn () => $this->vouchers->contra(a('1110')->id, a('1110')->id, '1', '2026-06-10', 'x'))->toThrow(PostingRejected::class, 'different');
        expect(fn () => $this->vouchers->payment(a('1110')->id, '2026-06-10', 'x', [['account_id' => a('1110')->id, 'amount' => '1']]))->toThrow(PostingRejected::class, 'Contra');
        expect(fn () => $this->vouchers->payment(a('1110')->id, '2026-06-10', 'x', [['account_id' => a('6100')->id, 'amount' => '0']]))->toThrow(PostingRejected::class, 'greater than zero');
    });

    it('requires accounting.cash', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
        actingInTenant($this->tenant);
        expect(fn () => $this->vouchers->receipt(a('1110')->id, '2026-06-10', 'x', [['account_id' => a('4900')->id, 'amount' => '1']]))->toThrow(AuthorizationException::class);
    });
});

describe('books', function () {
    it('builds the Day Book chronologically with balanced totals and filters', function () {
        $all = $this->books->dayBook('2026-06-01', '2026-06-30');
        expect(array_column($all['entries'], 'number'))->toBe(['RV-00001', 'PAY-00001', 'CV-00001', 'PAY-00002'])
            ->and($all['debit_total'])->toBe($all['credit_total'])
            ->and($all['debit_total'])->toBe('799.000'); // 35 + 12.5 + 300 + 451.5

        expect(array_column($this->books->dayBook('2026-06-01', '2026-06-30', ['voucher_type' => 'payment'])['entries'], 'number'))->toBe(['PAY-00001', 'PAY-00002'])
            ->and(count($this->books->dayBook('2026-06-01', '2026-06-30', ['account_id' => a('6100')->id])['entries']))->toBe(1);
    });

    it('builds the Cash Book with opening, daily totals, contra particulars and closing', function () {
        $cash = $this->books->cashBankBook(a('1110'), '2026-06-01', '2026-06-30');

        expect($cash['opening'])->toBe('500.000')
            ->and($cash['days'])->toHaveCount(2)
            ->and($cash['days'][0]['receipts'])->toBe('35.000')->and($cash['days'][0]['payments'])->toBe('12.500')->and($cash['days'][0]['closing'])->toBe('522.500')
            ->and($cash['days'][0]['rows'][0]['particulars'])->toBe('Visa service income')
            ->and($cash['days'][1]['rows'][0]['is_transfer'])->toBeTrue()
            ->and($cash['closing'])->toBe('222.500')
            ->and($cash['closing'])->toBe(app(LedgerService::class)->balance(a('1110'), '2026-06-30'));
    });

    it('builds a Bank Book per bank account and supports several banks', function () {
        $second = Account::create(['code' => '1121', 'name' => 'Bank Dhofar', 'type' => 'asset', 'subtype' => 'bank', 'parent_id' => a('1100')->id]);
        $this->vouchers->contra(a('1120')->id, $second->id, '1000', '2026-06-20', 'Fund second account');

        $main = $this->books->cashBankBook(a('1120'), '2026-06-01', '2026-06-30');
        $other = $this->books->cashBankBook($second, '2026-06-01', '2026-06-30');

        expect($main['opening'])->toBe('5000.000')->and($main['receipts_total'])->toBe('300.000')->and($main['payments_total'])->toBe('1451.500')
            ->and($main['closing'])->toBe('3848.500')
            ->and($other['closing'])->toBe('1000.000')
            ->and(BooksService::cashBankAccounts('bank'))->toHaveCount(2);
    });

    it('builds the General Ledger for all active accounts, agreeing with the trial balance', function () {
        $gl = collect($this->books->generalLedger('2026-06-01', '2026-06-30'));
        $tb = app(LedgerService::class)->trialBalance('2026-06-30');

        expect($gl->pluck('account')->all())->toContain('1110 · Cash in hand', '6100 · Rent', '3100 · Owner\'s capital');
        foreach ($tb['rows'] as $row) {
            $section = $gl->firstWhere('account_id', $row['account']->id);
            $natural = $row['account']->type->isDebitNormal() ? bcsub($row['debit'], $row['credit'], 3) : bcsub($row['credit'], $row['debit'], 3);
            expect($section['closing'])->toBe($natural);
        }
    });

    it('builds customer and supplier ledgers from tagged lines', function () {
        $c = $this->customer;
        $this->posting->post(VoucherType::Sales, '2026-06-10', 'Invoice INV-1', [['account' => a('1200'), 'debit' => '210', 'party' => $c], ['account' => a('4100'), 'credit' => '200'], ['account' => a('2300'), 'credit' => '10']]);
        $this->vouchers->receipt(a('1110')->id, '2026-06-15', 'Part payment', [['account_id' => a('1200')->id, 'amount' => '150', 'party' => "customer:{$c->id}"]]);
        $this->vouchers->payment(a('1120')->id, '2026-06-16', 'Advance to supplier', [['account_id' => a('2100')->id, 'amount' => '80', 'party' => "supplier:{$this->supplier->id}"]]);

        $cl = $this->books->partyLedger($c, '2026-06-01', '2026-06-30');
        expect(array_column($cl['lines'], 'balance'))->toBe(['210.000', '60.000'])->and($cl['closing'])->toBe('60.000');

        $sl = $this->books->partyLedger($this->supplier, '2026-06-01', '2026-06-30');
        expect($sl['closing'])->toBe('-80.000'); // we paid in advance: supplier owes us
    });

    it('excludes reversed effects (net zero) but still lists both vouchers', function () {
        $e = $this->vouchers->payment(a('1110')->id, '2026-06-20', 'Wrong', [['account_id' => a('6900')->id, 'amount' => '50']]);
        app(\App\Domain\Accounting\Services\JournalVoucherService::class)->reverse($e, '2026-06-21', 'Mistake');

        $cash = $this->books->cashBankBook(a('1110'), '2026-06-01', '2026-06-30');
        expect($cash['closing'])->toBe('222.500')
            ->and(collect($this->books->dayBook('2026-06-20', '2026-06-21')['entries'])->pluck('reversed')->all())->toBe([true, false]);
    });
});

describe('screens', function () {
    it('opens all book screens', function (string $path) {
        $this->get("/app/{$this->tenant->slug}/books/{$path}")->assertOk();
    })->with(['day-book', 'cash-book', 'bank-book', 'journal-book', 'general-ledger', 'customer-ledger', 'supplier-ledger', 'cash-bank-entry']);

    it('renders the books with data', function () {
        Livewire::test(DayBookPage::class)->assertSee('PAY-00002')->assertSee('June rent');
        Livewire::test(CashBookPage::class)->assertSee('Cash in hand')->assertSee('522.500')->assertSee('Transfer');
        Livewire::test(BankBookPage::class)->assertSee('Bank account')->assertSee('4848.500');
        Livewire::test(GeneralLedgerPage::class)->assertSee('6100 · Rent');
        Livewire::test(CustomerLedgerPage::class)->fillForm(['party_id' => $this->customer->id])->call('run')->assertSee($this->customer->name);
    });

    it('posts a receipt from the entry page', function () {
        Livewire::test(CashBankEntryPage::class)->callAction('receipt', data: [
            'account_id' => a('1110')->id, 'date' => '2026-06-25', 'narration' => 'Commission received',
            'splits' => [['account_id' => a('4500')->id, 'amount' => '20', 'party' => null, 'description' => null]],
        ])->assertNotified('Posted RV-00002');
    });

    it('restricts the books', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff))->get("/app/{$this->tenant->slug}/books/day-book")->assertForbidden();
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Auditor))->get("/app/{$this->tenant->slug}/books/day-book")->assertOk();
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Auditor))->get("/app/{$this->tenant->slug}/books/cash-bank-entry")->assertForbidden();
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Cashier))->get("/app/{$this->tenant->slug}/books/cash-bank-entry")->assertOk();
    });
});
