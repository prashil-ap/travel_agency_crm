<?php

namespace App\Models;

use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Tenancy\Models\Tenant;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Spatie\Permission\Traits\HasRoles;

/**
 * Users are global identities. Tenant access is granted only through active tenant_user memberships.
 * platform_role grants access to the platform panel ONLY — never implicit access to tenant data.
 */
#[Fillable(['name', 'email', 'password', 'locale', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasTenants
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $attributes = [
        'is_active' => true,
        'platform_role' => null,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'platform_role' => PlatformRole::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * In-app notifications, limited to the current organisation when one is active (a user may
     * belong to several). Filament's bell, unread count and history all go through this relation.
     */
    public function notifications(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        $tenantId = app(\App\Domain\Tenancy\TenantContext::class)->id();

        return $this->morphMany(\Illuminate\Notifications\DatabaseNotification::class, 'notifiable')
            ->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))
            ->latest();
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class)
            ->withPivot(['is_active', 'is_owner'])
            ->withTimestamps();
    }

    /** Active memberships in operational tenants. */
    public function activeTenants(): BelongsToMany
    {
        return $this->tenants()
            ->wherePivot('is_active', true)
            ->where('tenants.status', 'active');
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return match ($panel->getId()) {
            'platform' => $this->platform_role !== null,
            'app' => true, // tenant membership is checked per tenant in canAccessTenant()
            default => false,
        };
    }

    public function hasPlatformAbility(string $ability): bool
    {
        return $this->is_active && (bool) $this->platform_role?->allows($ability);
    }

    /**
     * Organisation owner (set at onboarding). Phase 4 replaces owner-only checks for
     * organisation settings with the granular 'settings.manage' permission.
     */
    public function isOwnerOf(Tenant $tenant): bool
    {
        return $this->activeTenants()->whereKey($tenant->getKey())->wherePivot('is_owner', true)->exists();
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->activeTenants()->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Tenant
            && $this->activeTenants()->whereKey($tenant->getKey())->exists();
    }
}
