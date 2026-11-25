<?php

namespace App\Domain\Tenancy\Jobs\Middleware;

use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Closure;

class RestoreTenantContext
{
    public function handle(object $job, Closure $next): void
    {
        $tenant = $job->tenantId ? Tenant::query()->find($job->tenantId) : null;

        if (! $tenant) {
            throw new TenantContextMissing('Queued job has no valid tenant.');
        }

        if (! $tenant->isOperational()) {
            $job->delete(); // tenant suspended/inactive: do not process its work

            return;
        }

        app(TenantContext::class)->run($tenant, fn () => $next($job));
    }
}
