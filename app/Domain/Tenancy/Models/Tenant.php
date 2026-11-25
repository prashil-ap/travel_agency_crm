<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\Enums\TenantStatus;
use App\Models\User;
use Database\Factories\TenantFactory;
use Filament\Models\Contracts\HasName;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Domain\Platform\Models\Subscription;
use App\Domain\Platform\Models\SubscriptionEvent;
use App\Domain\Platform\Models\SubscriptionPayment;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A travel agency organisation (the SaaS tenant). This model is NOT tenant-scoped itself.
 */
#[UseFactory(TenantFactory::class)]
class Tenant extends Model implements HasName
{
    use HasFactory, SoftDeletes;

    protected $attributes = [
        'status' => 'active',
        'timezone' => 'Asia/Muscat',
        'base_currency' => 'OMR',
        'default_locale' => 'en',
        'country_code' => 'OM',
    ];

    protected $fillable = [
        'name', 'slug', 'legal_name', 'status', 'timezone', 'base_currency',
        'default_locale', 'country_code', 'settings', 'suspended_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'settings' => 'array',
            'suspended_at' => 'datetime',
        ];
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot(['is_active', 'is_owner'])
            ->withTimestamps();
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function currentSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->where('is_current', true);
    }

    public function subscriptionPayments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function subscriptionEvents(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class);
    }

    /** Account is active AND has a subscription in an access-granting state. */
    public function hasActiveAccess(): bool
    {
        return $this->isOperational() && (bool) $this->currentSubscription?->allowsAccess();
    }

    public function isOperational(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
