<?php

namespace App\Domain\Tenancy\Jobs;

use App\Domain\Tenancy\Jobs\Middleware\RestoreTenantContext;

/**
 * Use on queued jobs that operate on tenant data. Captures the dispatching tenant
 * and restores it on the worker via job middleware.
 *
 * Classes using this must call $this->captureTenant() in their constructor.
 */
trait TenantAware
{
    public ?int $tenantId = null;

    protected function captureTenant(): void
    {
        $this->tenantId = app(\App\Domain\Tenancy\TenantContext::class)->getOrFail()->getKey();
    }

    public function middleware(): array
    {
        return [new RestoreTenantContext];
    }
}
