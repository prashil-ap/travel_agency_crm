<?php

namespace App\Domain\Parties\Models;

use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Enums\CustomerType;
use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Individual or corporate customer. Credit fields are configuration only and can be changed
 * solely through CreditProfileService (permission + audit). Outstanding balance and available
 * credit are derived from the receivables ledger once accounting is in place.
 */
#[UseFactory(CustomerFactory::class)]
class Customer extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    /** Fields that only CreditProfileService may change. */
    public const CREDIT_FIELDS = ['credit_enabled', 'credit_limit', 'payment_terms_days', 'credit_status', 'credit_hold_reason'];

    protected $attributes = [
        'currency' => 'OMR', 'credit_enabled' => false, 'credit_limit' => '0.000', 'payment_terms_days' => 0,
        'credit_status' => 'active', 'status' => 'active',
    ];

    protected $fillable = [
        'type', 'name', 'legal_name', 'phone', 'email', 'nationality', 'address', 'city', 'country',
        'cr_number', 'tax_number', 'currency', 'status', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'type' => CustomerType::class,
            'status' => PartyStatus::class,
            'credit_status' => CreditStatus::class,
            'credit_enabled' => 'boolean',
            'credit_limit' => 'decimal:3',
            'payment_terms_days' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Customer $customer) {
            $customer->code ??= app(DocumentNumberer::class)->next('customer');
            $customer->created_by ??= auth()->id();
        });

        static::updating(function (Customer $customer) {
            if ($customer->isDirty('code')) {
                throw new \LogicException('Customer codes are permanent.');
            }
        });
    }

    public function isCorporate(): bool
    {
        return $this->type === CustomerType::Corporate;
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class);
    }

    public function travellers(): HasMany
    {
        return $this->hasMany(Traveller::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
