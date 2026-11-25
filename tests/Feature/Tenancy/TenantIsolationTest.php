<?php

use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Tests\Fixtures\TenantProbe;

beforeEach(function () {
    $this->a = Tenant::factory()->create();
    $this->b = Tenant::factory()->create();

    actingInTenant($this->a);
    $this->probeA = TenantProbe::create(['code' => 'X1', 'name' => 'A record']);
    actingInTenant($this->b);
    $this->probeB = TenantProbe::create(['code' => 'X1', 'name' => 'B record']);
});

it('only returns the current tenant records', function () {
    actingInTenant($this->a);
    expect(TenantProbe::pluck('name')->all())->toBe(['A record']);

    actingInTenant($this->b);
    expect(TenantProbe::pluck('name')->all())->toBe(['B record']);
});

it('cannot load another tenant record by id (IDOR)', function () {
    actingInTenant($this->a);

    expect(TenantProbe::find($this->probeB->id))->toBeNull();
    expect(fn () => TenantProbe::findOrFail($this->probeB->id))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class);
});

it('cannot update or delete another tenant record via query builder', function () {
    actingInTenant($this->a);

    expect(TenantProbe::whereKey($this->probeB->id)->update(['name' => 'hacked']))->toBe(0);
    expect(TenantProbe::whereKey($this->probeB->id)->delete())->toBe(0);

    actingInTenant($this->b);
    expect($this->probeB->fresh()->name)->toBe('B record');
});

it('fills tenant_id from context', function () {
    actingInTenant($this->a);

    expect(TenantProbe::create(['code' => 'X2', 'name' => 'n'])->tenant_id)->toBe($this->a->id);
});

it('never allows tenant_id to be mass-assigned, even if a model lists it as fillable', function () {
    actingInTenant($this->a);

    expect(fn () => TenantProbe::create(['code' => 'X2', 'name' => 'n', 'tenant_id' => $this->b->id]))
        ->toThrow(Illuminate\Database\Eloquent\MassAssignmentException::class);
});

it('refuses to create a record for a different tenant when set explicitly', function () {
    actingInTenant($this->a);
    $probe = new TenantProbe(['code' => 'X3', 'name' => 'n']);
    $probe->tenant_id = $this->b->id;

    expect(fn () => $probe->save())->toThrow(LogicException::class);
});

it('makes tenant_id immutable', function () {
    actingInTenant($this->a);
    $this->probeA->tenant_id = $this->b->id;

    expect(fn () => $this->probeA->save())->toThrow(LogicException::class);
});

it('fails closed when no tenant context is set', function () {
    app(TenantContext::class)->forget();

    expect(fn () => TenantProbe::count())->toThrow(TenantContextMissing::class);
    expect(fn () => TenantProbe::create(['code' => 'Z', 'name' => 'z']))->toThrow(TenantContextMissing::class);
});

it('allows explicit opt-out of the scope for platform-level jobs', function () {
    app(TenantContext::class)->forget();

    expect(TenantProbe::withoutGlobalScope(TenantScope::class)->count())->toBe(2);
});

it('enforces tenant-aware unique indexes', function () {
    // Same code in two tenants is allowed (created in beforeEach); duplicate within one tenant is not.
    actingInTenant($this->a);

    expect(fn () => TenantProbe::create(['code' => 'X1', 'name' => 'dup']))->toThrow(QueryException::class);
});

it('restores the previous context after run()', function () {
    $ctx = actingInTenant($this->a) ? app(TenantContext::class) : null;

    $inner = $ctx->run($this->b, fn () => TenantProbe::pluck('name')->all());

    expect($inner)->toBe(['B record'])->and($ctx->id())->toBe($this->a->id);
});
