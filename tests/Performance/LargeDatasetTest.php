<?php

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountingPeriod;
use App\Domain\Accounting\Services\FinancialStatements;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Dashboard\AgencyDashboard;
use App\Domain\Flights\Services\BookingProfitability;
use App\Domain\MasterData\Models\Airline;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Services\AgeingService;
use App\Domain\Parties\Services\CustomerCreditService;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\DB;

/**
 * Volume test — run on demand:  PERF=1 php artisan test tests/Performance
 *
 * Bulk-loads one agency with a large dataset (raw inserts, test database only) and measures the
 * heaviest screens: time and number of SQL queries. A query count that grows with the data
 * (N+1) is the real scalability problem; the thresholds below fail the test if it comes back.
 */
beforeEach(function () {
    if (! env('PERF')) {
        $this->markTestSkipped('Volume test: run with PERF=1');
    }
});

function perfLoad(Tenant $t, int $customers, int $invoices, int $receipts, int $entries, int $bookings): array
{
    $now = now()->toDateTimeString();
    $today = now();
    $ins = function (string $table, array $rows) { foreach (array_chunk($rows, 1000) as $chunk) DB::table($table)->insert($chunk); };

    // Customers
    $rows = [];
    for ($i = 1; $i <= $customers; $i++) {
        $rows[] = ['tenant_id' => $t->id, 'code' => 'PC-'.str_pad($i, 6, '0', STR_PAD_LEFT), 'type' => $i % 5 ? 'individual' : 'corporate', 'name' => "Perf Customer {$i}",
            'currency' => 'OMR', 'status' => 'active', 'credit_enabled' => $i <= 10, 'credit_limit' => $i <= 10 ? '1000000' : '0', 'payment_terms_days' => 30,
            'credit_status' => 'active', 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('customers', $rows);
    $custIds = DB::table('customers')->where('tenant_id', $t->id)->orderBy('id')->pluck('id')->all();
    $heavy = $custIds[0];

    // Invoices: 25% open, rest paid (each paid/partly paid has an allocation from a receipt).
    $rows = [];
    for ($i = 1; $i <= $invoices; $i++) {
        $date = $today->copy()->subDays($i % 400)->toDateString();
        $cust = $i % 10 === 0 ? $heavy : $custIds[$i % count($custIds)];
        $status = $i % 4 === 0 ? 'issued' : ($i % 4 === 1 ? 'partially_paid' : 'paid');
        $rows[] = ['tenant_id' => $t->id, 'type' => 'invoice', 'number' => 'INV-P'.str_pad($i, 7, '0', STR_PAD_LEFT), 'customer_id' => $cust, 'status' => $status,
            'issue_date' => $date, 'due_date' => $today->copy()->subDays($i % 400)->addDays(15)->toDateString(), 'currency' => 'OMR', 'exchange_rate' => 1,
            'subtotal' => '100.000', 'total' => '105.000', 'total_base' => '105.000', 'tax_total' => '5.000', 'tax_total_base' => '5.000',
            'issued_at' => $now, 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('sales_documents', $rows);
    $docs = DB::table('sales_documents')->where('tenant_id', $t->id)->orderBy('id')->get(['id', 'customer_id', 'status']);

    $rows = [];
    for ($i = 1; $i <= $receipts; $i++) {
        $rows[] = ['tenant_id' => $t->id, 'number' => 'RCT-P'.str_pad($i, 7, '0', STR_PAD_LEFT), 'customer_id' => $custIds[$i % count($custIds)], 'receipt_date' => $today->copy()->subDays($i % 400)->toDateString(),
            'currency' => 'OMR', 'exchange_rate' => 1, 'amount' => '105.000', 'amount_base' => '105.000', 'method' => 'cash', 'status' => 'issued', 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('receipts', $rows);
    $receiptIds = DB::table('receipts')->where('tenant_id', $t->id)->orderBy('id')->pluck('id')->all();
    $morph = (new \App\Domain\Billing\Models\Receipt)->getMorphClass();
    $rows = [];
    $r = 0;
    foreach ($docs as $d) {
        if ($d->status === 'issued') continue;
        $rows[] = ['tenant_id' => $t->id, 'allocatable_type' => $morph, 'allocatable_id' => $receiptIds[$r++ % count($receiptIds)], 'sales_document_id' => $d->id,
            'amount' => $d->status === 'paid' ? '105.000' : '50.000', 'allocated_on' => $today->toDateString(), 'created_at' => $now];
    }
    $ins('document_allocations', $rows);

    // Journal: balanced 2-line entries spread over the year across income/expense/cash/bank/receivable.
    $acc = Account::where('is_group', false)->pluck('id', 'code');
    $pairs = [['1200', '4100'], ['1110', '1200'], ['5100', '2100'], ['2100', '1120'], ['6100', '1120'], ['1120', '4300']];
    $period = AccountingPeriod::orderBy('id')->first();
    $rows = [];
    for ($i = 1; $i <= $entries; $i++) {
        $rows[] = ['tenant_id' => $t->id, 'number' => 'JV-P'.str_pad($i, 7, '0', STR_PAD_LEFT), 'entry_date' => $today->copy()->startOfYear()->addDays($i % max(1, $today->dayOfYear))->toDateString(),
            'accounting_period_id' => $period->id, 'voucher_type' => 'journal', 'narration' => "Perf {$i}", 'total' => '50.000', 'posted_at' => $now, 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('journal_entries', $rows);
    $entryRows = DB::table('journal_entries')->where('tenant_id', $t->id)->where('number', 'like', 'JV-P%')->orderBy('id')->get(['id', 'entry_date']);
    $rows = [];
    foreach ($entryRows as $k => $e) {
        [$dr, $cr] = $pairs[$k % count($pairs)];
        $rows[] = ['tenant_id' => $t->id, 'journal_entry_id' => $e->id, 'line_no' => 1, 'account_id' => $acc[$dr], 'debit' => '50.000', 'credit' => '0', 'entry_date' => $e->entry_date, 'created_at' => $now, 'updated_at' => $now];
        $rows[] = ['tenant_id' => $t->id, 'journal_entry_id' => $e->id, 'line_no' => 2, 'account_id' => $acc[$cr], 'debit' => '0', 'credit' => '50.000', 'entry_date' => $e->entry_date, 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('journal_lines', $rows);

    // Bookings with passengers and tickets.
    $rows = [];
    for ($i = 1; $i <= $bookings; $i++) {
        $rows[] = ['tenant_id' => $t->id, 'reference' => 'BK-P'.str_pad($i, 7, '0', STR_PAD_LEFT), 'customer_id' => $custIds[$i % count($custIds)],
            'booking_date' => $today->copy()->subDays($i % 200)->toDateString(), 'type' => 'flight', 'trip_type' => 'return', 'status' => 'ticketed', 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('bookings', $rows);
    $bookingIds = DB::table('bookings')->where('tenant_id', $t->id)->orderBy('id')->pluck('id')->all();
    $rows = [];
    foreach ($bookingIds as $b) {
        $rows[] = ['tenant_id' => $t->id, 'booking_id' => $b, 'first_name' => 'Pax', 'last_name' => "P{$b}", 'passenger_type' => 'adult', 'created_at' => $now, 'updated_at' => $now];
    }
    $ins('booking_passengers', $rows);
    $pax = DB::table('booking_passengers')->where('tenant_id', $t->id)->pluck('id', 'booking_id');
    $airline = Airline::value('id');
    $rows = [];
    $n = 0;
    foreach ($bookingIds as $k => $b) {
        foreach (range(1, $k % 4 === 0 ? 2 : 1) as $_) {
            $n++;
            $rows[] = ['tenant_id' => $t->id, 'booking_id' => $b, 'passenger_id' => $pax[$b], 'airline_id' => $airline, 'ticket_number' => '910'.str_pad($n, 10, '0', STR_PAD_LEFT),
                'issue_date' => $today->copy()->subDays($k % 200)->toDateString(), 'currency' => 'OMR', 'exchange_rate' => 1, 'purchase_cost' => '90.000', 'selling_price' => '110.000',
                'purchase_cost_base' => '90.000', 'selling_price_base' => '110.000', 'profit_base' => '20.000', 'status' => 'issued', 'created_at' => $now, 'updated_at' => $now];
        }
    }
    $ins('tickets', $rows);

    return ['heavy' => $heavy, 'tickets' => $n];
}

/** @return array{ms: float, queries: int} */
function perfMeasure(callable $fn): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $start = hrtime(true);
    $fn();
    $ms = (hrtime(true) - $start) / 1e6;
    $q = count(DB::getQueryLog());
    DB::disableQueryLog();

    return ['ms' => round($ms, 1), 'queries' => $q];
}

it('keeps heavy screens fast and query counts flat on a large dataset', function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($tenant);
    $tenant->refresh();
    $admin = staffWithRole($tenant, SystemRole::OrganisationAdmin);
    $this->actingAs($admin);
    postWithoutVerification($tenant);

    $sizes = ['customers' => (int) env('PERF_CUSTOMERS', 1000), 'invoices' => (int) env('PERF_INVOICES', 25000), 'receipts' => (int) env('PERF_RECEIPTS', 15000),
        'entries' => (int) env('PERF_ENTRIES', 40000), 'bookings' => (int) env('PERF_BOOKINGS', 8000)];
    $load = perfMeasure(function () use ($tenant, $sizes, &$meta) { $meta = perfLoad($tenant, ...array_values($sizes)); });
    actingInTenant($tenant);

    if (env('PERF_EXPLAIN')) {
        $plan = DB::select("EXPLAIN SELECT account_id, SUM(debit), SUM(credit) FROM journal_lines WHERE tenant_id = ? AND entry_date BETWEEN ? AND ?
            AND journal_entry_id NOT IN (SELECT id FROM journal_entries WHERE tenant_id = ? AND voucher_type = 'closing') GROUP BY account_id",
            [$tenant->id, now()->startOfYear()->toDateString(), now()->toDateString(), $tenant->id]);
        fwrite(STDOUT, "\nEXPLAIN P&L sums:\n".collect($plan)->map(fn ($r) => "  {$r->table}: type={$r->type} key={$r->key} rows={$r->rows} extra={$r->Extra}")->implode("\n")."\n");
    }

    $heavy = Customer::find($meta['heavy']);
    $year = now()->startOfYear()->toDateString();
    $today = now()->toDateString();
    $results = [
        'Dashboard (all sections)' => perfMeasure(fn () => app(AgencyDashboard::class)->for($admin)),
        'Credit summary (customer with ~2,500 invoices)' => perfMeasure(fn () => app(CustomerCreditService::class)->summary($heavy)),
        'Customer ageing (all open invoices)' => perfMeasure(fn () => app(AgeingService::class)->customers()),
        'Trial balance' => perfMeasure(fn () => app(LedgerService::class)->trialBalance($today)),
        'Profit and loss (year to date)' => perfMeasure(fn () => app(FinancialStatements::class)->profitAndLoss($year, $today)),
        'Balance sheet' => perfMeasure(fn () => app(FinancialStatements::class)->balanceSheet($today)),
        'Monthly income & expense (12 months)' => perfMeasure(fn () => app(FinancialStatements::class)->monthly((int) now()->year)),
        'Booking profitability (last 30 days)' => perfMeasure(fn () => app(BookingProfitability::class)->report(now()->subDays(30)->toDateString(), $today)),
        'Invoices list page (HTTP)' => perfMeasure(fn () => $this->get("/app/{$tenant->slug}/invoices")->assertOk()),
        'Dashboard page (HTTP)' => perfMeasure(fn () => $this->get("/app/{$tenant->slug}")->assertOk()),
    ];

    $report = sprintf("\nDataset: %s customers, %s invoices, %s receipts, %s journal lines, %s bookings / %s tickets (loaded in %ss)\n",
        number_format($sizes['customers']), number_format($sizes['invoices']), number_format($sizes['receipts']), number_format($sizes['entries'] * 2),
        number_format($sizes['bookings']), number_format($meta['tickets']), round($load['ms'] / 1000, 1));
    foreach ($results as $name => $r) {
        $report .= sprintf("  %-50s %9s ms %7s queries\n", $name, number_format($r['ms'], 1), $r['queries']);
    }
    fwrite(STDOUT, $report);
    file_put_contents(storage_path('logs/perf-report.txt'), $report);

    // Query counts must not grow with the data (no N+1). Generous ceilings, independent of row counts.
    foreach ($results as $name => $r) {
        expect($r['queries'])->toBeLessThan(150, "{$name} ran {$r['queries']} queries");
    }
});
