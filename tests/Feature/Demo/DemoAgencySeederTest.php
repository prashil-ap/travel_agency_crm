<?php

use App\Domain\Accounting\Models\PostingRequest;
use App\Domain\Accounting\Services\FinancialStatements;
use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Database\Seeders\DemoAgencySeeder;

/**
 * The demo agency is built through the real services (permissions, verification, posting). This
 * keeps it working as the app evolves: if a rule changes, the demo seed fails here first.
 * Also covers a regression: ticket charges on posted tickets with verification on used to crash
 * because PostingGateway read a `created_by` column that ticket events do not have.
 */
it('seeds a complete, balanced demo agency with one user per role', function () {
    $this->seed(DemoAgencySeeder::class);

    $tenant = Tenant::where('slug', DemoAgencySeeder::SLUG)->firstOrFail();
    app(TenantContext::class)->set($tenant);

    foreach (DemoAgencySeeder::USERS as [$email, $name, $role]) {
        $user = User::where('email', $email)->firstOrFail();
        expect($user->canAccessTenant($tenant))->toBeTrue()
            ->and($user->roles()->pluck('name')->all())->toContain($role->englishLabel());
    }

    expect(SalesDocument::where('type', 'invoice')->whereNotNull('number')->count())->toBeGreaterThanOrEqual(6)
        ->and(Ticket::where('status', 'cancelled')->exists())->toBeTrue()
        ->and(Ticket::where('status', 'reissued')->exists())->toBeTrue()
        ->and(PostingRequest::where('status', 'pending')->count())->toBe(3);    // demo queue: invoice, receipt, credit override

    $tb = app(LedgerService::class)->trialBalance(now()->toDateString());
    expect($tb['debit_total'])->toBe($tb['credit_total'])
        ->and(app(FinancialStatements::class)->balanceSheet(now()->toDateString())['balanced'])->toBeTrue();

    // Idempotent: a second run changes nothing.
    $this->seed(DemoAgencySeeder::class);
    expect(Tenant::where('slug', DemoAgencySeeder::SLUG)->count())->toBe(1);
});

it('refuses to seed demo data in production unless explicitly allowed', function () {
    // Call the seeder directly: `db:seed` would stop at its own interactive production prompt.
    app()->detectEnvironment(fn () => 'production');
    try {
        app(DemoAgencySeeder::class)->run();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(Tenant::where('slug', DemoAgencySeeder::SLUG)->exists())->toBeFalse();
});
