<?php

use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\MasterData\Models\Currency;
use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\MasterData\Services\MasterDataSearch;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Shared\Money\Money;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantProvisioner;

function mdTenant(array $modules = null): Tenant
{
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules($modules ?? Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($tenant);

    return $tenant->refresh();
}

describe('reference data', function () {
    it('ships the required airlines, airports and currencies', function () {
        expect(Airline::where('iata_code', 'WY')->value('name'))->toBe('Oman Air')
            ->and(Airline::where('iata_code', 'OV')->value('name'))->toBe('SalamAir')
            ->and(Airline::whereIn('iata_code', ['EK', 'QR', 'EY'])->count())->toBe(3)
            ->and(Airport::where('iata_code', 'MCT')->value('timezone'))->toBe('Asia/Muscat')
            ->and(Airport::whereIn('iata_code', ['SLL', 'DXB', 'DOH', 'AUH'])->count())->toBe(4)
            ->and(Currency::decimalsFor('OMR'))->toBe(3)
            ->and(Currency::decimalsFor('USD'))->toBe(2)
            ->and(Currency::decimalsFor('JPY'))->toBe(0);
    });

    it('has unique platform IATA codes and valid timezones', function () {
        $codes = Airport::whereNull('tenant_id')->pluck('iata_code');
        expect($codes->duplicates())->toBeEmpty();
        expect(Airline::whereNull('tenant_id')->pluck('iata_code')->duplicates())->toBeEmpty();

        foreach (Airport::whereNull('tenant_id')->pluck('timezone')->unique() as $tz) {
            expect(in_array($tz, timezone_identifiers_list(), true))->toBeTrue("Invalid timezone {$tz}");
        }
    });
});

describe('shared catalogue isolation', function () {
    it('shows platform + own custom records, never another tenant custom records', function () {
        $a = mdTenant();
        $b = mdTenant();

        actingInTenant($a);
        $custom = Airline::create(['name' => 'Alpha Charter', 'iata_code' => 'ZZ']);
        expect($custom->tenant_id)->toBe($a->id);

        actingInTenant($b);
        expect(Airline::find($custom->id))->toBeNull()
            ->and(Airline::where('iata_code', 'WY')->exists())->toBeTrue();

        app(TenantContext::class)->forget();
        expect(Airline::find($custom->id))->toBeNull(); // platform view: platform records only
    });

    it('stops tenants changing platform records and stops tenant_id spoofing', function () {
        actingInTenant(mdTenant());
        $wy = Airline::where('iata_code', 'WY')->first();

        expect(fn () => $wy->update(['name' => 'Hacked']))->toThrow(LogicException::class);
        expect(fn () => $wy->delete())->toThrow(LogicException::class);

        $custom = new Airline(['name' => 'X']);
        $custom->tenant_id = 999999;
        $custom->save();
        expect($custom->tenant_id)->toBe(app(TenantContext::class)->id());
    });

    it('lets the platform create shared records with no tenant', function () {
        app(TenantContext::class)->forget();
        $airport = Airport::create(['name' => 'Test Field', 'iata_code' => 'qqq', 'city' => 'X', 'country' => 'OM', 'timezone' => 'Asia/Muscat']);

        expect($airport->tenant_id)->toBeNull()->and($airport->iata_code)->toBe('QQQ');
    });
});

describe('autocomplete', function () {
    it('ranks exact IATA codes first, then name/city matches', function () {
        actingInTenant(mdTenant());
        $search = app(MasterDataSearch::class);

        expect(array_values($search->airports('MCT'))[0])->toStartWith('MCT')
            ->and(array_values($search->airports('muscat'))[0])->toStartWith('MCT')
            ->and(array_values($search->airlines('wy'))[0])->toBe('Oman Air (WY)')
            ->and(array_values($search->airlines('Oman'))[0])->toBe('Oman Air (WY)')
            ->and(array_values($search->airports('OOMS'))[0])->toStartWith('MCT');
    });

    it('boosts frequently selected records for this tenant only', function () {
        $a = mdTenant();
        $b = mdTenant();
        actingInTenant($a);
        $search = app(MasterDataSearch::class);
        $sharjah = Airport::where('iata_code', 'SHJ')->first();

        $before = array_keys($search->airports('international'));
        foreach (range(1, 20) as $i) {
            $search->recordUsage($sharjah);
        }
        expect(array_keys($search->airports('international'))[0])->toBe($sharjah->id)
            ->and(array_keys($search->airports(''))[0])->toBe($sharjah->id);

        actingInTenant($b);
        expect(array_keys($search->airports('international')))->toBe($before);
    });

    it('treats wildcards literally and excludes inactive records', function () {
        actingInTenant(mdTenant());
        Airline::create(['name' => 'Dormant Air', 'iata_code' => 'QZ', 'is_active' => false]);

        expect(app(MasterDataSearch::class)->airlines('%'))->toBe([])
            ->and(app(MasterDataSearch::class)->airlines('Dormant'))->toBe([]);
    });
});

describe('service categories', function () {
    it('provisions defaults per tenant and hides categories of disabled modules', function () {
        $tenant = mdTenant([Module::Hotels]);
        actingInTenant($tenant);

        $codes = ServiceCategory::available()->pluck('code')->all();
        expect(ServiceCategory::count())->toBe(12)
            ->and($codes)->toContain('flight_ticket', 'dummy_ticket', 'hotel', 'service_fee')
            ->and($codes)->not->toContain('visa', 'tour');

        app(ModuleAccess::class)->disable($tenant, Module::Hotels);
        expect(ServiceCategory::available()->pluck('code')->all())->not->toContain('hotel');
    });

    it('protects default categories', function () {
        actingInTenant(mdTenant());
        $c = ServiceCategory::where('code', 'flight_ticket')->first();

        expect(fn () => $c->delete())->toThrow(LogicException::class);
        expect(fn () => $c->update(['code' => 'x']))->toThrow(LogicException::class);
        $c = $c->fresh();
        $c->update(['name' => 'Air ticket']);
        expect($c->fresh()->name)->toBe('Air ticket');
    });
});

describe('money and exchange rates', function () {
    it('rounds half-up to currency minor units without floats', function () {
        expect(Money::round('1.2345', 3))->toBe('1.235')
            ->and(Money::round('1.2344', 3))->toBe('1.234')
            ->and(Money::round('-1.2345', 3))->toBe('-1.235')
            ->and(Money::round('2.5', 0))->toBe('3')
            ->and(Money::round('0.0004', 3))->toBe('0.000')
            ->and(Money::add('0.1', '0.2'))->toBe('0.3000000000')
            ->and(Money::format('1234.5', 'OMR', 3))->toBe('OMR 1,234.500');
        expect(fn () => Money::normalize('1e3'))->toThrow(InvalidArgumentException::class);
    });

    it('converts using the latest rate effective on the transaction date', function () {
        $tenant = mdTenant();
        $this->actingAs(staffWithRole($tenant, SystemRole::Accountant));
        actingInTenant($tenant);
        $fx = app(ExchangeRateService::class);

        $fx->setRate('USD', '0.38450', '2026-01-01');
        $fx->setRate('USD', '0.38500', '2026-02-01');

        expect($fx->toBase('100', 'USD', '2026-01-15'))->toBe(['rate' => '0.38450000', 'base_amount' => '38.450', 'base_currency' => 'OMR'])
            ->and($fx->toBase('100', 'USD', '2026-03-01')['base_amount'])->toBe('38.500')
            ->and($fx->toBase('12.3456', 'OMR')['base_amount'])->toBe('12.346')
            ->and($fx->toBase('1', 'usd', '2026-02-01')['rate'])->toBe('0.38500000');

        expect(fn () => $fx->rateFor('USD', '2025-12-31'))->toThrow(MissingExchangeRate::class);
        expect(fn () => $fx->rateFor('EUR'))->toThrow(MissingExchangeRate::class);
    });

    it('validates rates, replaces same-day rates with audit, and isolates tenants', function () {
        $a = mdTenant();
        $b = mdTenant();
        actingInTenant($a);
        $fx = app(ExchangeRateService::class);

        expect(fn () => $fx->setRate('OMR', '1', now()))->toThrow(InvalidArgumentException::class);
        expect(fn () => $fx->setRate('USD', '0', now()))->toThrow(InvalidArgumentException::class);
        expect(fn () => $fx->setRate('XXX', '1', now()))->toThrow(InvalidArgumentException::class);

        $fx->setRate('AED', '0.1047', '2026-01-01');
        $fx->setRate('AED', '0.1048', '2026-01-01');
        expect(App\Domain\MasterData\Models\ExchangeRate::count())->toBe(1)
            ->and(App\Domain\Audit\Models\AuditLog::where('action', 'exchange_rate.updated')->first()->old_values['rate'])->toBe('0.10470000');

        actingInTenant($b);
        expect(fn () => app(ExchangeRateService::class)->rateFor('AED', '2026-01-02'))->toThrow(MissingExchangeRate::class);
    });
});

describe('screens and permissions', function () {
    it('shows master data to members and restricts management', function () {
        $tenant = mdTenant();
        $admin = staffWithRole($tenant, SystemRole::OrganisationAdmin);
        $booking = staffWithRole($tenant, SystemRole::BookingStaff);
        $accountant = staffWithRole($tenant, SystemRole::Accountant);

        $this->actingAs($booking)->get("/app/{$tenant->slug}/airlines")->assertOk()->assertSee("Air Arabia Abu Dhabi");
        $this->actingAs($booking)->get("/app/{$tenant->slug}/airports")->assertOk();
        $this->actingAs($admin)->get("/app/{$tenant->slug}/service-categories")->assertOk()->assertSee('Dummy ticket');
        $this->actingAs($accountant)->get("/app/{$tenant->slug}/exchange-rates")->assertOk();
        $this->actingAs($booking)->get("/app/{$tenant->slug}/exchange-rates")->assertOk(); // view only (needed to invoice in foreign currency)
        $this->actingAs(memberOf($tenant))->get("/app/{$tenant->slug}/exchange-rates")->assertForbidden(); // no role

        actingInTenant($tenant);
        $custom = Airline::create(['name' => 'Own', 'iata_code' => 'QY']);
        $wy = Airline::where('iata_code', 'WY')->first();
        expect($booking->can('create', Airline::class))->toBeFalse()
            ->and($admin->can('create', Airline::class))->toBeTrue()
            ->and($admin->can('update', $custom))->toBeTrue()
            ->and($admin->can('update', $wy))->toBeFalse()
            ->and($accountant->can('create', App\Domain\MasterData\Models\ExchangeRate::class))->toBeTrue()
            ->and($booking->can('create', App\Domain\MasterData\Models\ExchangeRate::class))->toBeFalse();
    });

    it('lets only super admins manage the platform catalogue', function () {
        $this->actingAs(platformUser())->get('/platform/airlines')->assertOk()->assertSee('Air Arabia Abu Dhabi');
        $this->actingAs(platformUser(App\Domain\Platform\Enums\PlatformRole::SupportAdmin))->get('/platform/airlines')->assertForbidden();
    });

    it('offers new permissions to existing default roles once, respecting removals', function () {
        $tenant = mdTenant();
        $role = app(App\Domain\Staff\RoleProvisioner::class)->role($tenant, SystemRole::Accountant);
        actingInTenant($tenant);
        expect($role->hasPermissionTo('settings.exchange_rates'))->toBeTrue();

        $role->revokePermissionTo('settings.exchange_rates');
        app(TenantProvisioner::class)->provision($tenant);

        expect($role->fresh()->hasPermissionTo('settings.exchange_rates'))->toBeFalse();
    });
});
