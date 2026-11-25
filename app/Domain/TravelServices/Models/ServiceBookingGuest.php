<?php

namespace App\Domain\TravelServices\Models;

use App\Domain\Parties\Models\Traveller;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceBookingGuest extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['service_booking_id', 'traveller_id', 'full_name', 'guest_type'];

    protected function tenantParents(): array
    {
        return ['service_booking_id' => ServiceBooking::class, 'traveller_id' => Traveller::class];
    }

    public function serviceBooking(): BelongsTo
    {
        return $this->belongsTo(ServiceBooking::class);
    }
}
