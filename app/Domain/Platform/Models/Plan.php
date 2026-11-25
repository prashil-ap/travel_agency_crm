<?php

namespace App\Domain\Platform\Models;

use App\Domain\Platform\Enums\BillingInterval;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UseFactory(PlanFactory::class)]
class Plan extends Model
{
    use HasFactory;

    protected $attributes = [
        'currency' => 'OMR', 'trial_days' => 14, 'grace_days' => 7, 'monthly_price' => '0.000',
        'annual_price' => '0.000', 'is_active' => true, 'is_public' => true, 'sort_order' => 0,
        'allows_custom_roles' => false, 'allows_advanced_reports' => false, 'allows_accounting' => false,
    ];

    protected $fillable = [
        'code', 'name', 'description', 'monthly_price', 'annual_price', 'currency', 'trial_days', 'grace_days',
        'max_users', 'max_branches', 'max_storage_mb', 'allows_custom_roles', 'allows_advanced_reports',
        'allows_accounting', 'extra_limits', 'is_active', 'is_public', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            // decimal:3 keeps money as strings, never floats.
            'monthly_price' => 'decimal:3',
            'annual_price' => 'decimal:3',
            'max_users' => 'integer',
            'max_branches' => 'integer',
            'max_storage_mb' => 'integer',
            'trial_days' => 'integer',
            'grace_days' => 'integer',
            'allows_custom_roles' => 'boolean',
            'allows_advanced_reports' => 'boolean',
            'allows_accounting' => 'boolean',
            'extra_limits' => 'array',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function priceFor(BillingInterval $interval): string
    {
        return $interval === BillingInterval::Annual ? $this->annual_price : $this->monthly_price;
    }
}
