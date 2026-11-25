<?php

namespace App\Domain\Parties\Models;

use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Parties\Enums\SupplierType;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Supplier. Payable balances are derived from the supplier ledger (Phase 13), never stored here. */
#[UseFactory(SupplierFactory::class)]
class Supplier extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected $attributes = [
        'currency' => 'OMR', 'payment_terms_days' => 0, 'credit_enabled' => false, 'credit_limit' => '0.000', 'status' => 'active',
    ];

    protected $fillable = [
        'name', 'type', 'contact_person', 'phone', 'email', 'address', 'city', 'country', 'tax_number', 'currency',
        'payment_terms_days', 'credit_enabled', 'credit_limit', 'bank_details', 'status', 'notes',
    ];

    protected $hidden = ['bank_details'];

    protected function casts(): array
    {
        return [
            'type' => SupplierType::class,
            'status' => PartyStatus::class,
            'credit_enabled' => 'boolean',
            'credit_limit' => 'decimal:3',
            'payment_terms_days' => 'integer',
            'bank_details' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Supplier $supplier) {
            $supplier->code ??= app(DocumentNumberer::class)->next('supplier');
            $supplier->created_by ??= auth()->id();
        });

        static::updating(function (Supplier $supplier) {
            if ($supplier->isDirty('code')) {
                throw new \LogicException('Supplier codes are permanent.');
            }
        });
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }
}
