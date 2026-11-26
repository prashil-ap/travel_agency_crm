<?php

use App\Domain\MasterData\Models\Currency;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Modules\Module;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Shared\Money\Money;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    actingInTenant($this->tenant);
    $this->actingAs($this->admin);
});

it('renders English left-to-right by default', function () {
    $this->get("/app/{$this->tenant->slug}/expenses")->assertOk()
        ->assertSee('dir="ltr"', false)->assertSee('Expenses')->assertSee('Finance');
});

it('switches the user to Arabic and renders right-to-left with translated navigation', function () {
    $this->from("/app/{$this->tenant->slug}")->get('/locale/ar')->assertRedirect("/app/{$this->tenant->slug}");
    expect($this->admin->fresh()->locale)->toBe('ar');
    actingInTenant($this->tenant);

    $this->get("/app/{$this->tenant->slug}/expenses")->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee('المصروفات')      // Expenses
        ->assertSee('المالية')        // Finance (navigation group)
        ->assertSee('عمليات السفر');  // Travel operations

    actingInTenant($this->tenant);
    $this->get("/app/{$this->tenant->slug}/expenses/create")->assertOk()->assertSee('تاريخ المصروف'); // Expense date label
});

it('falls back to the organisation default language, and rejects unsupported locales', function () {
    $this->tenant->forceFill(['default_locale' => 'ar'])->save();
    $this->admin->forceFill(['locale' => null])->save();
    actingInTenant($this->tenant);
    $this->get("/app/{$this->tenant->slug}")->assertOk()->assertSee('dir="rtl"', false);

    $this->get('/locale/fr')->assertNotFound();
});

it('keeps OMR at three decimals and converts currencies with exact decimal maths', function () {
    expect(Currency::decimalsFor('OMR'))->toBe(3)
        ->and(Money::round('10.0005', 3))->toBe('10.001')   // half-up at the third decimal
        ->and(Money::round('0.1', 3))->toBe('0.100')
        ->and(Money::round(Money::add('0.1', '0.2'), 3))->toBe('0.300'); // no float drift (0.1 + 0.2 = exactly 0.3)

    app(ExchangeRateService::class)->setRate('USD', '0.38500000', now()->subDay());
    $conv = app(ExchangeRateService::class)->toBase('49.99', 'USD', now());
    expect($conv)->toMatchArray(['base_amount' => '19.246', 'base_currency' => 'OMR']);
});

it('sends baseline security headers', function () {
    $this->get('/app/login')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security'); // only over HTTPS
});

it('writes a compressed database backup when mysqldump is available', function () {
    $dump = env('BACKUP_MYSQLDUMP_PATH') ?: (is_file('C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqldump.exe') ? 'C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysqldump.exe' : null);
    if (! $dump) {
        $this->markTestSkipped('mysqldump not available in this environment.');
    }
    putenv("BACKUP_MYSQLDUMP_PATH={$dump}");
    $_ENV['BACKUP_MYSQLDUMP_PATH'] = $_SERVER['BACKUP_MYSQLDUMP_PATH'] = $dump;

    $before = glob(storage_path('app/backups/db-*.sql.gz')) ?: [];
    $this->artisan('backup:database', ['--keep' => 0])->assertSuccessful();
    $new = array_values(array_diff(glob(storage_path('app/backups/db-*.sql.gz')) ?: [], $before));
    expect($new)->toHaveCount(1);
    expect(gzdecode(file_get_contents($new[0])))->toContain('CREATE TABLE `journal_lines`');
    @unlink($new[0]);
});
