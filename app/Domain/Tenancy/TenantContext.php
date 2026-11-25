<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantContextMissing;
use App\Domain\Tenancy\Models\Tenant;
use Closure;

/**
 * Single source of truth for "which tenant is this request/job/command running for".
 * Registered as a scoped singleton so it resets between requests and queued jobs.
 */
class TenantContext
{
    private ?Tenant $tenant = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    /** @throws TenantContextMissing */
    public function getOrFail(): Tenant
    {
        return $this->tenant ?? throw new TenantContextMissing;
    }

    public function forget(): void
    {
        $this->tenant = null;
    }

    /**
     * Run a callback inside a tenant context, restoring the previous context afterwards.
     *
     * @template T
     * @param  Closure(Tenant): T  $callback
     * @return T
     */
    public function run(Tenant $tenant, Closure $callback): mixed
    {
        $previous = $this->tenant;
        $this->tenant = $tenant;

        try {
            return $callback($tenant);
        } finally {
            $this->tenant = $previous;
        }
    }
}
