<?php

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\FinancialStatements;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Modules\Module;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Reports\ReportExporter;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Filament\App\Pages\Reports\BalanceSheetPage;
use App\Filament\App\Pages\Reports\ProfitLossPage;
use App\Filament\App\Pages\TrialBalancePage;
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
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->actingAs($this->accountant);
    postWithoutVerification($this->tenant);
    $this->fs = app(FinancialStatements::class);

    $a = fn ($c) => Account::where('code', $c)->firstOrFail();
    $p = app(PostingService::class);
    $this->d1 = now()->startOfMonth()->toDateString();
    $this->d2 = now()->startOfMonth()->addDays(1)->toDateString();
    $p->post(VoucherType::Journal, $this->d1, 'Capital', [['account' => $a('1120'), 'debit' => '5000'], ['account' => $a('3100'), 'credit' => '5000']]);
    $p->post(VoucherType::Sales, $this->d1, 'Ticket sales', [['account' => $a('1200'), 'debit' => '1050'], ['account' => $a('4100'), 'credit' => '1000'], ['account' => $a('2300'), 'credit' => '50']]);
    $p->post(VoucherType::Purchase, $this->d1, 'Ticket cost', [['account' => $a('5100'), 'debit' => '800'], ['account' => $a('2100'), 'credit' => '800']]);
    $p->post(VoucherType::Payment, $this->d2, 'Rent', [['account' => $a('6100'), 'debit' => '150'], ['account' => $a('1110'), 'credit' => '150']]);
    $p->post(VoucherType::Receipt, $this->d2, 'Collection', [['account' => $a('1110'), 'debit' => '400'], ['account' => $a('1200'), 'credit' => '400']]);
});

it('builds profit and loss with gross and net profit', function () {
    $p = $this->fs->profitAndLoss(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());
    expect($p)->toMatchArray(['total_income' => '1000.000', 'total_cost_of_sales' => '800.000', 'gross_profit' => '200.000', 'total_expenses' => '150.000', 'net_profit' => '50.000'])
        ->and(array_column($p['cost_of_sales'], 'code'))->toBe(['5100'])->and(array_column($p['expenses'], 'code'))->toBe(['6100']);
});

it('excludes year-end closing entries from profit and loss but not from the balance sheet', function () {
    $a = fn ($c) => Account::where('code', $c)->firstOrFail();
    app(PostingService::class)->post(VoucherType::Closing, $this->d2, 'Close', [
        ['account' => $a('4100'), 'debit' => '1000'], ['account' => $a('5100'), 'credit' => '800'], ['account' => $a('6100'), 'credit' => '150'], ['account' => $a('3200'), 'credit' => '50'],
    ]);
    expect($this->fs->profitAndLoss($this->d1, $this->d2)['net_profit'])->toBe('50.000');
    $b = $this->fs->balanceSheet($this->d2);
    expect($b['current_earnings'])->toBe('0.000')->and(collect($b['equity'])->firstWhere('code', '3200')['amount'])->toBe('50.000')->and($b['balanced'])->toBeTrue();
});

it('builds a balanced balance sheet including unclosed earnings', function () {
    $b = $this->fs->balanceSheet(now()->toDateString());
    expect($b)->toMatchArray(['total_assets' => '5900.000', 'total_liabilities' => '850.000', 'current_earnings' => '50.000', 'total_equity' => '5050.000', 'balanced' => true]);
    expect(collect($b['assets'])->pluck('amount', 'code')->all())->toBe(['1110' => '250.000', '1120' => '5000.000', '1200' => '650.000']);
});

it('reports a day with cash movement and twelve months with totals', function () {
    $d = $this->fs->daily($this->d2);
    expect($d['pnl']['net_profit'])->toBe('-150.000')->and($d['cash_in'])->toBe('400.000')->and($d['cash_out'])->toBe('150.000');
    expect(collect($d['cash'])->firstWhere('code', '1110'))->toMatchArray(['opening' => '0.000', 'in' => '400.000', 'out' => '150.000', 'closing' => '250.000']);

    $m = $this->fs->monthly((int) now()->year);
    expect($m['months'])->toHaveCount(12)->and($m['totals'])->toMatchArray(['income' => '1000.000', 'profit' => '50.000'])
        ->and($m['months'][(int) now()->month - 1]['profit'])->toBe('50.000');
});

it('exports the same table to CSV, XLSX and PDF, audited and permission-checked', function () {
    $table = ['title' => 'Profit and loss', 'subtitle' => 'Test', 'columns' => [['label' => 'Account'], ['label' => 'Amount', 'numeric' => true]],
        'rows' => [['cells' => ['Ticket sales', '1000.000']], ['cells' => ['Net profit', '50.000'], 'style' => 'total']]];
    $x = app(ReportExporter::class);

    $csv = $x->download($table, 'csv');
    ob_start(); $csv->sendContent(); $body = ob_get_clean();
    expect($body)->toContain('Ticket sales')->toContain('1000.000')->and($csv->headers->get('content-disposition'))->toContain('.csv');

    $xlsx = $x->download($table, 'xlsx');
    ob_start(); $xlsx->sendContent(); $bin = ob_get_clean();
    expect(substr($bin, 0, 2))->toBe('PK');

    $pdf = $x->download($table, 'pdf');
    ob_start(); $pdf->sendContent(); $doc = ob_get_clean();
    expect(substr($doc, 0, 4))->toBe('%PDF');
    expect(AuditLog::where('action', 'report.exported')->count())->toBe(3);

    $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
    expect(fn () => $x->download($table, 'csv'))->toThrow(AuthorizationException::class);
});

it('serves the report pages, exports from them and hides them without permission', function () {
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);

    foreach (['profit-and-loss' => 'Gross profit', 'balance-sheet' => 'Balanced', 'daily' => 'Net for the day', 'monthly' => 'Monthly income and expense'] as $slug => $text) {
        $this->get("/app/{$this->tenant->slug}/reports/{$slug}")->assertOk()->assertSee($text);
        actingInTenant($this->tenant);
    }

    Livewire::test(ProfitLossPage::class)->assertSee('Ticket sales')->callAction('export_csv')->assertFileDownloaded();
    Livewire::test(BalanceSheetPage::class)->set('data.as_at', $this->d1)->call('run')->assertSee('Balanced');
    Livewire::test(TrialBalancePage::class)->callAction('export_xlsx')->assertFileDownloaded();

    $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
    actingInTenant($this->tenant);
    $this->get("/app/{$this->tenant->slug}/reports/profit-and-loss")->assertForbidden();
});
