<?php

namespace App\Domain\Platform\Models;

use App\Domain\Platform\Enums\PaymentMethod;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Manually recorded subscription payment. Immutable once created. */
class SubscriptionPayment extends Model
{
    protected $fillable = [
        'tenant_id', 'subscription_id', 'amount', 'currency', 'paid_on', 'method', 'reference',
        'period_start', 'period_end', 'notes', 'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:3',
            'paid_on' => 'date',
            'period_start' => 'date',
            'period_end' => 'date',
            'method' => PaymentMethod::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Subscription payments are immutable.'));
        static::deleting(fn () => throw new LogicException('Subscription payments cannot be deleted.'));
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
