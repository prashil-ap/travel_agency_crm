<?php

namespace App\Domain\Flights\Models;

use App\Domain\Flights\Enums\PassengerType;
use App\Domain\Parties\Models\Traveller;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Passenger snapshot on a booking (names as ticketed). Optionally linked to a saved Traveller;
 * the snapshot is kept even if the traveller record later changes.
 */
class BookingPassenger extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = [
        'booking_id', 'traveller_id', 'passenger_type', 'title', 'first_name', 'last_name', 'date_of_birth',
        'nationality', 'passport_number', 'passport_expiry', 'phone', 'email',
    ];

    protected $hidden = ['passport_number'];

    protected function casts(): array
    {
        return [
            'passenger_type' => PassengerType::class,
            'date_of_birth' => 'date',
            'passport_expiry' => 'date',
            'passport_number' => 'encrypted',
        ];
    }

    protected function tenantParents(): array
    {
        return ['booking_id' => Booking::class, 'traveller_id' => Traveller::class];
    }

    protected function setFirstNameAttribute(string $v): void
    {
        $this->attributes['first_name'] = mb_strtoupper(trim($v));
    }

    protected function setLastNameAttribute(string $v): void
    {
        $this->attributes['last_name'] = mb_strtoupper(trim($v));
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function traveller(): BelongsTo
    {
        return $this->belongsTo(Traveller::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'passenger_id');
    }

    /** Airline style: SURNAME/FIRSTNAME MR */
    public function ticketName(): string
    {
        return trim("{$this->last_name}/{$this->first_name} ".strtoupper((string) $this->title));
    }
}
