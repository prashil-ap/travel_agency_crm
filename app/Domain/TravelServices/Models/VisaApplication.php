<?php

namespace App\Domain\TravelServices\Models;

use App\Domain\Parties\Models\Traveller;
use App\Domain\TravelServices\Enums\VisaStatus;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisaApplication extends ServiceDetail
{
    protected $fillable = [
        'service_booking_id', 'traveller_id', 'applicant_name', 'applicant_nationality', 'passport_number', 'destination_country',
        'visa_type', 'entry_type', 'duration_days', 'application_date', 'government_reference', 'valid_from', 'valid_until',
        'required_documents',
    ];

    protected $hidden = ['passport_number'];

    protected function casts(): array
    {
        return [
            'application_status' => VisaStatus::class,
            'application_date' => 'date',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'duration_days' => 'integer',
            'passport_number' => 'encrypted',
            'required_documents' => 'array',
        ];
    }

    protected function tenantParents(): array
    {
        return parent::tenantParents() + ['traveller_id' => Traveller::class];
    }

    public function traveller(): BelongsTo
    {
        return $this->belongsTo(Traveller::class);
    }
}
