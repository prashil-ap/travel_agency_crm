<?php

namespace App\Domain\Flights\Models;

use App\Domain\Flights\Enums\BookingStatus;
use App\Domain\Flights\Enums\BookingType;
use App\Domain\Flights\Enums\TripType;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A manually recorded booking (PNR) with passengers and tickets. Created via BookingService. */
class Booking extends Model
{
    use BelongsToTenant, SoftDeletes, ValidatesTenantParents;

    protected $attributes = ['type' => 'flight', 'trip_type' => 'return', 'status' => 'draft'];

    protected $fillable = ['pnr', 'customer_id', 'supplier_id', 'booking_date', 'type', 'trip_type', 'notes'];

    protected function casts(): array
    {
        return [
            'booking_date' => 'date',
            'type' => BookingType::class,
            'trip_type' => TripType::class,
            'status' => BookingStatus::class,
        ];
    }

    protected function tenantParents(): array
    {
        return ['customer_id' => Customer::class, 'supplier_id' => Supplier::class];
    }

    protected static function booted(): void
    {
        static::updating(function (Booking $b) {
            if ($b->isDirty('reference')) {
                throw new \LogicException('Booking references are permanent.');
            }
        });
    }

    protected function setPnrAttribute(?string $value): void
    {
        $this->attributes['pnr'] = $value ? strtoupper(trim($value)) : null;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function booker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'booked_by');
    }

    public function passengers(): HasMany
    {
        return $this->hasMany(BookingPassenger::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(TicketEvent::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
