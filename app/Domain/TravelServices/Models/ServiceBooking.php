<?php

namespace App\Domain\TravelServices\Models;

use App\Domain\Flights\Models\Booking;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\ServiceTypes;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Shared core of every non-flight travel service. Mutate via ServiceBookingService only.
 * Module-specific fields live in the detail relation (hotelStay, visaApplication, ...).
 */
class ServiceBooking extends Model
{
    use BelongsToTenant, SoftDeletes, ValidatesTenantParents;

    public const FINANCIAL_FIELDS = [
        'currency', 'exchange_rate', 'purchase_cost', 'selling_price', 'purchase_cost_base', 'selling_price_base',
        'profit_base', 'customer_id', 'module',
    ];

    protected $fillable = [
        'customer_id', 'supplier_id', 'booking_id', 'supplier_reference', 'service_date', 'end_date', 'currency', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'module' => Module::class,
            'status' => ServiceStatus::class,
            'service_date' => 'date',
            'end_date' => 'date',
            'exchange_rate' => 'decimal:8',
            'purchase_cost' => 'decimal:3', 'selling_price' => 'decimal:3',
            'purchase_cost_base' => 'decimal:3', 'selling_price_base' => 'decimal:3', 'profit_base' => 'decimal:3',
            'financially_posted_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return ['customer_id' => Customer::class, 'supplier_id' => Supplier::class, 'booking_id' => Booking::class];
    }

    protected static function booted(): void
    {
        static::updating(function (ServiceBooking $s) {
            if ($s->isDirty(['reference', 'module'])) {
                throw new \LogicException('Reference and module are permanent.');
            }
            if ($s->getOriginal('financially_posted_at') !== null && $s->isDirty(self::FINANCIAL_FIELDS)) {
                throw new \LogicException('This service is posted to accounting; correct it with a cancellation or refund.');
            }
        });
    }

    public function scopeForModule(Builder $query, Module $module): Builder
    {
        return $query->where('module', $module->value);
    }

    public function isPosted(): bool
    {
        return $this->financially_posted_at !== null;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function flightBooking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'booking_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function guests(): HasMany
    {
        return $this->hasMany(ServiceBookingGuest::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(ServiceBookingEvent::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function hotelStay(): HasOne
    {
        return $this->hasOne(HotelStay::class);
    }

    public function visaApplication(): HasOne
    {
        return $this->hasOne(VisaApplication::class);
    }

    public function package(): HasOne
    {
        return $this->hasOne(PackageBooking::class);
    }

    public function insurancePolicy(): HasOne
    {
        return $this->hasOne(InsurancePolicy::class);
    }

    public function transfer(): HasOne
    {
        return $this->hasOne(Transfer::class);
    }

    /** The module-specific detail record. */
    public function detail(): ?Model
    {
        return $this->{ServiceTypes::get($this->module)->relation};
    }
}
