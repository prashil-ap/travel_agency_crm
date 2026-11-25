<?php

namespace App\Domain\Platform\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only subscription history. */
class SubscriptionEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id', 'subscription_id', 'event', 'from_plan_id', 'to_plan_id', 'from_status', 'to_status', 'meta', 'user_id',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Subscription history is append-only.'));
        static::deleting(fn () => throw new LogicException('Subscription history is append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fromPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'from_plan_id');
    }

    public function toPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'to_plan_id');
    }
}
