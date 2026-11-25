<?php

namespace App\Domain\Parties\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerContact extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['customer_id', 'name', 'position', 'phone', 'email', 'is_primary', 'can_authorise_bookings'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'can_authorise_bookings' => 'boolean'];
    }

    protected function tenantParents(): array
    {
        return ['customer_id' => Customer::class];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
