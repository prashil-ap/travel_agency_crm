<?php

use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\Jobs\Middleware\RestoreTenantContext;
use App\Domain\Tenancy\Jobs\TenantAware;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Support\TenantCache;
use App\Domain\Tenancy\Support\TenantStorage;
use App\Domain\Tenancy\TenantContext;

it('prefixes cache keys per tenant so values never leak', function () {
    $a = Tenant::factory()->create();
    $b = Tenant::factory()->create();
    $cache = app(TenantCache::class);

    actingInTenant($a);
    $cache->put('dashboard', 'A');
    actingInTenant($b);

    expect($cache->get('dashboard'))->toBeNull();
    $cache->put('dashboard', 'B');
    actingInTenant($a);
    expect($cache->get('dashboard'))->toBe('A');
});

it('partitions storage paths per tenant and rejects traversal', function () {
    $a = actingInTenant(Tenant::factory()->create());
    $storage = app(TenantStorage::class);

    expect($storage->path('tickets/t1.pdf'))->toBe("tenants/{$a->id}/tickets/t1.pdf");
    expect(fn () => $storage->path('../other/x.pdf'))->toThrow(InvalidArgumentException::class);
    expect($storage->ownsPath('tenants/999999/tickets/t1.pdf'))->toBeFalse();
});

it('restores tenant context inside queued jobs', function () {
    $tenant = actingInTenant(Tenant::factory()->create());

    $job = new class
    {
        use TenantAware;

        public ?int $seen = null;

        public function __construct()
        {
            $this->captureTenant();
        }

        public function delete(): void {}
    };

    app(TenantContext::class)->forget();

    (new RestoreTenantContext)->handle($job, function ($job) {
        $job->seen = app(TenantContext::class)->id();
    });

    expect($job->seen)->toBe($tenant->id)
        ->and(app(TenantContext::class)->has())->toBeFalse();
});

it('refuses to run a tenant job without a tenant', function () {
    $job = new class { public ?int $tenantId = null; };

    expect(fn () => (new RestoreTenantContext)->handle($job, fn () => null))
        ->toThrow(TenantContextMissing::class);
});

it('skips jobs for suspended tenants', function () {
    $tenant = Tenant::factory()->suspended()->create();
    $job = new class { public ?int $tenantId; public bool $deleted = false; public bool $ran = false; public function delete(): void { $this->deleted = true; } };
    $job->tenantId = $tenant->id;

    (new RestoreTenantContext)->handle($job, function ($j) { $j->ran = true; });

    expect($job->ran)->toBeFalse()->and($job->deleted)->toBeTrue();
});
