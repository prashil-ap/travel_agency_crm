<?php

namespace App\Domain\Flights\Models;

use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** One flight leg. Times are local to the respective airport (as printed on the ticket). */
class TicketSegment extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = [
        'ticket_id', 'sequence', 'airline_id', 'flight_number', 'departure_airport_id', 'arrival_airport_id',
        'departure_at', 'arrival_at', 'booking_class',
    ];

    protected function casts(): array
    {
        return ['departure_at' => 'datetime', 'arrival_at' => 'datetime', 'sequence' => 'integer'];
    }

    protected function tenantParents(): array
    {
        return [
            'ticket_id' => Ticket::class, 'airline_id' => Airline::class,
            'departure_airport_id' => Airport::class, 'arrival_airport_id' => Airport::class,
        ];
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }

    public function departureAirport(): BelongsTo
    {
        return $this->belongsTo(Airport::class, 'departure_airport_id');
    }

    public function arrivalAirport(): BelongsTo
    {
        return $this->belongsTo(Airport::class, 'arrival_airport_id');
    }

    /** Departure instant in UTC, using the departure airport's timezone. */
    public function departureUtc(): Carbon
    {
        return Carbon::parse($this->departure_at->format('Y-m-d H:i:s'), $this->departureAirport->timezone)->utc();
    }

    public function arrivalUtc(): Carbon
    {
        return Carbon::parse($this->arrival_at->format('Y-m-d H:i:s'), $this->arrivalAirport->timezone)->utc();
    }
}
