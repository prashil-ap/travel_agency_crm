<?php

namespace App\Domain\TravelServices\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Base for module detail rows (one per service booking). */
abstract class ServiceDetail extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected function tenantParents(): array
    {
        return ['service_booking_id' => ServiceBooking::class];
    }

    public function serviceBooking(): BelongsTo
    {
        return $this->belongsTo(ServiceBooking::class);
    }
}
