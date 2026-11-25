<?php

namespace App\Domain\Parties\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A person who travels (passenger). Passport number is encrypted at rest. */
class Traveller extends Model
{
    use BelongsToTenant, SoftDeletes, ValidatesTenantParents;

    protected $fillable = [
        'customer_id', 'title', 'first_name', 'last_name', 'date_of_birth', 'gender', 'nationality',
        'passport_number', 'passport_country', 'passport_expiry', 'phone', 'email', 'is_authorised',
    ];

    protected $hidden = ['passport_number'];

    protected function casts(): array
    {
        return [
            'passport_number' => 'encrypted',
            'date_of_birth' => 'date',
            'passport_expiry' => 'date',
            'is_authorised' => 'boolean',
        ];
    }

    protected function tenantParents(): array
    {
        return ['customer_id' => Customer::class];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function getFullNameAttribute(): string
    {
        return trim(($this->title ? $this->title.' ' : '').$this->first_name.' '.$this->last_name);
    }

    /** Masked for lists and logs, e.g. ****4821. */
    public function maskedPassport(): ?string
    {
        $p = $this->passport_number;

        return $p ? str_repeat('*', max(0, strlen($p) - 4)).substr($p, -4) : null;
    }
}
