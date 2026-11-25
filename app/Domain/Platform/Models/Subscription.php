<?php

namespace App\Domain\Platform\Models;

use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Enums\SubscriptionStatus;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Platform-owned record (has tenant_id but is NOT tenant-scoped: tenants never edit it).
 * Mutate only via SubscriptionService so history and audit are always written.
 */
class Subscription extends Model
{
    protected $attributes = ['is_current' => true, 'currency' => 'OMR', 'billing_interval' => 'monthly'];

    protected $fillable = [
        'tenant_id', 'plan_id', 'status', 'billing_interval', 'price', 'currency', 'starts_at', 'trial_ends_at',
        'ends_at', 'grace_ends_at', 'suspended_at', 'suspension_reason', 'cancelled_at', 'is_current',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'billing_interval' => BillingInterval::class,
            'price' => 'decimal:3',
            'starts_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'suspended_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_current' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    public function allowsAccess(): bool
    {
        return $this->status->allowsAccess();
    }
}
