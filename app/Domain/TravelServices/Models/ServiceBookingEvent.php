<?php

namespace App\Domain\TravelServices\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only history of a service booking (same amount model as flight ticket events). */
class ServiceBookingEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'service_booking_id', 'type', 'currency', 'exchange_rate',
        'supplier_charge', 'customer_charge', 'supplier_refund', 'customer_refund',
        'supplier_charge_base', 'customer_charge_base', 'supplier_refund_base', 'customer_refund_base',
        'reason', 'details', 'user_id',
    ];

    protected function casts(): array
    {
        $money = array_fill_keys([
            'supplier_charge', 'customer_charge', 'supplier_refund', 'customer_refund',
            'supplier_charge_base', 'customer_charge_base', 'supplier_refund_base', 'customer_refund_base',
        ], 'decimal:3');

        return $money + ['details' => 'array', 'exchange_rate' => 'decimal:8', 'created_at' => 'datetime', 'financially_posted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (ServiceBookingEvent $e) {
            if (array_diff(array_keys($e->getDirty()), ['financially_posted_at'])) {
                throw new LogicException('Service history is append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Service history is append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
