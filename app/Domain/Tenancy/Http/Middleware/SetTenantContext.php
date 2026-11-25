<?php

namespace App\Domain\Tenancy\Http\Middleware;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs inside the tenant (app) panel after Filament has resolved and authorised the tenant
 * from the URL. Re-verifies membership + tenant status server-side and binds TenantContext.
 */
class SetTenantContext
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();
        $user = $request->user();

        abort_unless($tenant instanceof Tenant && $user, 404);
        // 404 rather than 403: do not reveal whether another tenant's slug exists.
        abort_unless($user->canAccessTenant($tenant), 404);

        $this->context->set($tenant);

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }
}
