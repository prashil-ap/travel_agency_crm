<?php

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Exceptions\PlanLimitExceeded;
use App\Domain\Platform\Models\Plan;
use App\Domain\Tenancy\Models\Tenant;

/**
 * Reads plan limits and current usage. Branch/storage counters are wired in as those modules land.
 */
class UsageLimiter
{
    public function activeUsers(Tenant $tenant): int
    {
        return $tenant->users()->wherePivot('is_active', true)->count();
    }

    /** @return array<string, array{used:int, limit:int|null}> */
    public function usage(Tenant $tenant): array
    {
        $plan = $tenant->currentSubscription?->plan;

        return [
            'users' => ['used' => $this->activeUsers($tenant), 'limit' => $plan?->max_users],
            'branches' => ['used' => 0, 'limit' => $plan?->max_branches],
            'storage_mb' => ['used' => 0, 'limit' => $plan?->max_storage_mb],
        ];
    }

    public function assertCanAddUser(Tenant $tenant): void
    {
        $limit = $tenant->currentSubscription?->plan?->max_users;

        if ($limit !== null && $this->activeUsers($tenant) >= $limit) {
            throw new PlanLimitExceeded("Your plan allows a maximum of {$limit} active users.");
        }
    }

    /** Ensure current usage fits a target plan (used before downgrades). */
    public function assertFits(Tenant $tenant, Plan $plan): void
    {
        if ($plan->max_users !== null && $this->activeUsers($tenant) > $plan->max_users) {
            throw new PlanLimitExceeded("The {$plan->name} plan allows {$plan->max_users} users; this tenant has {$this->activeUsers($tenant)} active users.");
        }
    }
}
