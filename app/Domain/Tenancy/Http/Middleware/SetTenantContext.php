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

        // Livewire update requests re-run this middleware as "persistent middleware" in a pipeline whose
        // final step is a no-op, BEFORE the component hydrates. Clearing the context on the way out
        // would leave hydrate/actions without a tenant (fail-closed scope -> 404, permissions -> 403).
        // The context is request-scoped, so on those requests we leave it set for the rest of the request.
        if (app(\Livewire\Mechanisms\HandleRequests\HandleRequests::class)->isLivewireRoute()) {
            return $next($request);
        }

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }
}
