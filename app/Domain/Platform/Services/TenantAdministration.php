<?php

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Models\Plan;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Platform-side tenant lifecycle: onboarding, membership limits, activation and suspension. */
class TenantAdministration
{
    public function __construct(
        private SubscriptionService $subscriptions,
        private UsageLimiter $usage,
        private PlatformAudit $audit,
    ) {}

    /**
     * @param  array{name:string, slug?:?string, legal_name?:?string, timezone?:string, base_currency?:string, default_locale?:string, country_code?:string}  $tenantData
     * @param  array{name:string, email:string, password?:?string}  $owner
     */
    public function onboard(array $tenantData, Plan $plan, array $owner): Tenant
    {
        return DB::transaction(function () use ($tenantData, $plan, $owner) {
            $tenantData['slug'] = Str::slug($tenantData['slug'] ?? '' ?: $tenantData['name']);
            $tenant = Tenant::create($tenantData);

            $this->subscriptions->startTrial($tenant, $plan);

            $user = User::firstOrNew(['email' => Str::lower($owner['email'])]);
            if (! $user->exists) {
                $user->fill(['name' => $owner['name'], 'password' => $owner['password'] ?? Str::password(32)])->save();
            }
            $tenant->users()->attach($user->id, ['is_active' => true, 'is_owner' => true]);

            app(\App\Domain\Tenancy\TenantProvisioner::class)->provision($tenant);
            $roles = app(RoleProvisioner::class);
            app(TenantContext::class)->run($tenant, fn () => $user->assignRole($roles->role($tenant, SystemRole::OrganisationAdmin)));

            $this->audit->log('tenant.created', $tenant, properties: ['plan' => $plan->code, 'owner_email' => $user->email]);

            return $tenant->refresh();
        });
    }

    public function addMember(Tenant $tenant, User $user, bool $owner = false): void
    {
        DB::transaction(function () use ($tenant, $user, $owner) {
            Tenant::whereKey($tenant->id)->lockForUpdate()->first(); // serialise concurrent adds per tenant
            $this->usage->assertCanAddUser($tenant);
            $tenant->users()->syncWithoutDetaching([$user->id => ['is_active' => true, 'is_owner' => $owner]]);
        });
    }

    public function suspend(Tenant $tenant, string $reason): void
    {
        $tenant->update(['status' => TenantStatus::Suspended, 'suspended_at' => now()]);
        $this->audit->log('tenant.suspended', $tenant, properties: ['reason' => $reason]);
    }

    public function reactivate(Tenant $tenant): void
    {
        $tenant->update(['status' => TenantStatus::Active, 'suspended_at' => null]);
        $this->audit->log('tenant.reactivated', $tenant);
    }

    public function deactivate(Tenant $tenant, string $reason): void
    {
        $tenant->update(['status' => TenantStatus::Inactive]);
        $this->audit->log('tenant.deactivated', $tenant, properties: ['reason' => $reason]);
    }
}
