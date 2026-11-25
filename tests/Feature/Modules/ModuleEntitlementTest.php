<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Modules\Exceptions\ModuleChangeNotAllowed;
use App\Domain\Modules\Http\Middleware\EnsureModuleEnabled;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fixtures\HotelsFixturePage;
use Tests\Fixtures\TenantProbe;

function planWith(array $modules): Plan
{
    $plan = Plan::factory()->create();
    $plan->syncModules($modules);

    return $plan->fresh();
}

function tenantOn(Plan $plan): Tenant
{
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);

    return $tenant->refresh();
}

beforeEach(fn () => $this->access = app(ModuleAccess::class));

describe('registry', function () {
    it('only depends on modules that exist and never on itself, with no cycles', function () {
        foreach (Module::cases() as $m) {
            $seen = [];
            $walk = function (Module $x) use (&$walk, &$seen, $m) {
                foreach ($x->dependencies() as $d) {
                    expect($d)->not->toBe($m);
                    if (! isset($seen[$d->value])) {
                        $seen[$d->value] = true;
                        $walk($d);
                    }
                }
            };
            $walk($m);
        }
        expect(Module::core())->toHaveCount(5)->and(Module::optional())->toHaveCount(11);
    });

    it('auto-adds dependencies when a plan is given a module', function () {
        $plan = planWith([Module::Holidays, Module::Credit]);

        expect(array_map(fn ($m) => $m->value, $plan->modules()))
            ->toEqualCanonicalizing(['holidays', 'tours', 'credit', 'accounting']);
    });
});

describe('level 1: plan entitlement', function () {
    it('always enables core modules, even with no subscription', function () {
        $tenant = Tenant::factory()->create();

        foreach (Module::core() as $core) {
            expect($this->access->enabled($core, $tenant))->toBeTrue();
        }
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeFalse();
    });

    it('enables only optional modules in the plan', function () {
        $tenant = tenantOn(planWith([Module::Hotels]));

        expect($this->access->enabled(Module::Hotels, $tenant))->toBeTrue()
            ->and($this->access->enabled(Module::Visas, $tenant))->toBeFalse()
            ->and($this->access->entitled(Module::Visas, $tenant))->toBeFalse();
    });

    it('removes access immediately when the plan is downgraded and restores it on upgrade', function () {
        $this->actingAs(platformUser());
        $withHotels = planWith([Module::Hotels]);
        $tenant = tenantOn($withHotels);
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeTrue();

        $service = app(SubscriptionService::class);
        $service->changePlan($tenant->currentSubscription, planWith([]));
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeFalse();

        $service->changePlan($tenant->currentSubscription()->first(), $withHotels);
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeTrue();
    });

    it('updates tenants when the platform edits the plan modules', function () {
        $plan = planWith([Module::Hotels]);
        $tenant = tenantOn($plan);
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeTrue();

        $plan->syncModules([Module::Visas]);

        expect($this->access->enabled(Module::Hotels, $tenant))->toBeFalse()
            ->and($this->access->enabled(Module::Visas, $tenant))->toBeTrue();
    });
});

describe('level 2: organisation settings', function () {
    it('lets the organisation disable and re-enable an entitled module, with audit', function () {
        $tenant = tenantOn(planWith([Module::Hotels]));

        $this->access->disable($tenant, Module::Hotels);
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeFalse()
            ->and($this->access->entitled(Module::Hotels, $tenant))->toBeTrue();

        $this->access->enable($tenant, Module::Hotels);
        expect($this->access->enabled(Module::Hotels, $tenant))->toBeTrue();

        actingInTenant($tenant);
        expect(AuditLog::pluck('action')->all())->toBe(['module.disabled', 'module.enabled']);
    });

    it('refuses to enable a module that is not in the plan', function () {
        $tenant = tenantOn(planWith([]));

        expect(fn () => $this->access->enable($tenant, Module::Hotels))->toThrow(ModuleChangeNotAllowed::class);
    });

    it('refuses to disable core modules', function () {
        $tenant = tenantOn(planWith([]));

        expect(fn () => $this->access->disable($tenant, Module::Invoicing))->toThrow(ModuleChangeNotAllowed::class);
    });

    it('refuses to disable a module that an enabled module depends on', function () {
        $tenant = tenantOn(planWith([Module::Credit]));

        expect(fn () => $this->access->disable($tenant, Module::Accounting))
            ->toThrow(ModuleChangeNotAllowed::class, 'Credit Management');

        $this->access->disable($tenant, Module::Credit);
        $this->access->disable($tenant, Module::Accounting);
        expect($this->access->enabled(Module::Accounting, $tenant))->toBeFalse();
    });

    it('refuses to enable a module whose dependency is switched off', function () {
        $tenant = tenantOn(planWith([Module::Credit]));
        $this->access->disable($tenant, Module::Credit);
        $this->access->disable($tenant, Module::Accounting);

        expect(fn () => $this->access->enable($tenant, Module::Credit))->toThrow(ModuleChangeNotAllowed::class, 'Finance & Accounting');
    });

    it('isolates module settings per tenant', function () {
        $plan = planWith([Module::Hotels]);
        $a = tenantOn($plan);
        $b = tenantOn($plan);

        $this->access->disable($a, Module::Hotels);

        expect($this->access->enabled(Module::Hotels, $a))->toBeFalse()
            ->and($this->access->enabled(Module::Hotels, $b))->toBeTrue();
    });
});

describe('enforcement', function () {
    it('denies Filament pages of disabled modules (hidden from nav and blocked on direct URL)', function () {
        $tenant = tenantOn(planWith([Module::Hotels]));
        actingInTenant($tenant);
        expect(HotelsFixturePage::canAccess())->toBeTrue();

        $this->access->disable($tenant, Module::Hotels);
        expect(HotelsFixturePage::canAccess())->toBeFalse();
    });

    it('denies module pages with no tenant context', function () {
        expect(HotelsFixturePage::canAccess())->toBeFalse();
    });

    it('blocks custom routes through the module middleware', function () {
        $tenant = tenantOn(planWith([Module::Visas]));
        actingInTenant($tenant);
        $mw = app(EnsureModuleEnabled::class);

        expect($mw->handle(Request::create('/x'), fn () => response('ok'), 'visas')->getContent())->toBe('ok');
        expect(fn () => $mw->handle(Request::create('/x'), fn () => response('ok'), 'hotels'))
            ->toThrow(HttpException::class);
        expect(fn () => $mw->handle(Request::create('/x'), fn () => response('ok'), 'visas', 'hotels'))
            ->toThrow(HttpException::class);
    });

    it('preserves module data when disabled and shows it again when re-enabled', function () {
        $tenant = tenantOn(planWith([Module::Hotels]));
        actingInTenant($tenant);
        TenantProbe::create(['code' => 'H1', 'name' => 'hotel booking stand-in']);

        $this->access->disable($tenant, Module::Hotels);
        expect(TenantProbe::count())->toBe(1);

        $this->access->enable($tenant, Module::Hotels);
        expect(TenantProbe::count())->toBe(1)->and(HotelsFixturePage::canAccess())->toBeTrue();
    });
});
