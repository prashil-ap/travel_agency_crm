<?php

namespace App\Domain\Platform\Http\Middleware;

use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after SetTenantContext. Blocks the tenant workspace when the subscription is
 * expired, suspended, cancelled or missing. Grace period is allowed but flagged.
 * Historical data is untouched; access returns as soon as the subscription is renewed.
 */
class EnsureTenantSubscriptionActive
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $this->context->getOrFail();
        $subscription = $tenant->currentSubscription()->with('plan')->first();

        if (! $subscription?->allowsAccess()) {
            return response()->view('platform.subscription-inactive', [
                'tenant' => $tenant,
                'subscription' => $subscription,
            ], 402);
        }

        $tenant->setRelation('currentSubscription', $subscription);
        view()->share('tenantSubscription', $subscription);

        return $next($request);
    }
}
