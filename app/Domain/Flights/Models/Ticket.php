<?php

namespace App\Domain\Flights\Models;

use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Enums\TravelClass;
use App\Domain\MasterData\Models\Airline;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Manually entered airline ticket. Mutate only via TicketService so history, conversion and
 * booking status stay consistent. Once financially_posted_at is set (Phase 14), core financial
 * fields can no longer change.
 */
class Ticket extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    /** Fields frozen after accounting posting. */
    public const FINANCIAL_FIELDS = [
        'currency', 'exchange_rate', 'purchase_cost', 'selling_price', 'purchase_cost_base', 'selling_price_base', 'profit_base',
        'ticket_number', 'passenger_id', 'booking_id', 'airline_id', 'issue_date',
    ];

    protected $fillable = [
        'booking_id', 'passenger_id', 'airline_id', 'original_ticket_id', 'ticket_number', 'issue_date', 'travel_class',
        'baggage_allowance', 'fare_basis', 'currency', 'exchange_rate', 'purchase_cost', 'selling_price',
        'purchase_cost_base', 'selling_price_base', 'profit_base', 'status', 'issued_by', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'travel_class' => TravelClass::class,
            'status' => TicketStatus::class,
            'exchange_rate' => 'decimal:8',
            'purchase_cost' => 'decimal:3',
            'selling_price' => 'decimal:3',
            'purchase_cost_base' => 'decimal:3',
            'selling_price_base' => 'decimal:3',
            'profit_base' => 'decimal:3',
            'financially_posted_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return [
            'booking_id' => Booking::class, 'passenger_id' => BookingPassenger::class,
            'airline_id' => Airline::class, 'original_ticket_id' => self::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Ticket $t) {
            if ($t->getOriginal('financially_posted_at') !== null && $t->isDirty(self::FINANCIAL_FIELDS)) {
                throw new \LogicException('This ticket is posted to accounting; correct it with a cancellation, refund or reissue.');
            }
        });
        static::deleting(fn () => throw new \LogicException('Tickets are never deleted; void or cancel them.'));
    }

    public function isPosted(): bool
    {
        return $this->financially_posted_at !== null;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function passenger(): BelongsTo
    {
        return $this->belongsTo(BookingPassenger::class, 'passenger_id');
    }

    public function airline(): BelongsTo
    {
        return $this->belongsTo(Airline::class);
    }

    public function originalTicket(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_ticket_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'original_ticket_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function segments(): HasMany
    {
        return $this->hasMany(TicketSegment::class)->orderBy('sequence');
    }

    public function events(): HasMany
    {
        return $this->hasMany(TicketEvent::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** "WY 101 MCT-DXB 12 Jan" style summary. */
    public function routing(): string
    {
        $this->loadMissing('segments.departureAirport', 'segments.arrivalAirport');

        return $this->segments->map(fn (TicketSegment $s) => $s->departureAirport?->iata_code)
            ->push($this->segments->last()?->arrivalAirport?->iata_code)->filter()->implode('-');
    }
    public function journalEntry(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Domain\Accounting\Models\JournalEntry::class);
    }
}
