<?php

namespace App\Providers;

use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\PlatformAuditLog;
use App\Domain\Platform\Policies\PlanPolicy;
use App\Domain\Platform\Policies\PlatformAuditLogPolicy;
use App\Domain\Platform\Policies\TenantPolicy;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: reset per request and per queued job (Octane/queue safe).
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Plan::class, PlanPolicy::class);
        Gate::policy(PlatformAuditLog::class, PlatformAuditLogPolicy::class);

        if ($this->app->runningUnitTests()) {
            $this->loadMigrationsFrom(base_path('tests/Fixtures/migrations'));
        }

        // $table->tenant(); — standard tenant FK for tenant-owned tables. restrictOnDelete:
        // a tenant with financial history can never be hard-deleted by cascade.
        // Composite unique keys must lead with tenant_id, e.g. $table->unique(['tenant_id', 'code']).
        Blueprint::macro('tenant', function () {
            /** @var Blueprint $this */
            return $this->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
        });
    }
}
