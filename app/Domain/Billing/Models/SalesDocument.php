<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Parties\Models\Customer;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Money\Money;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

/**
 * Quotation, invoice, credit note or debit note. Mutate only via BillingService.
 * Issued documents are immutable apart from status/void/posting fields.
 */
class SalesDocument extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    /** Fields that may still change after a document is issued. */
    private const MUTABLE_AFTER_ISSUE = ['status', 'voided_at', 'voided_by', 'void_reason', 'financially_posted_at', 'journal_entry_id', 'credit_override_reason', 'credit_override_by', 'updated_at'];

    protected $fillable = [
        'customer_id', 'related_document_id', 'issue_date', 'due_date', 'valid_until', 'currency',
        'customer_reference', 'notes', 'terms',
    ];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'issue_date' => 'date', 'due_date' => 'date', 'valid_until' => 'date',
            'exchange_rate' => 'decimal:8',
            'subtotal' => 'decimal:3', 'discount_total' => 'decimal:3', 'tax_total' => 'decimal:3', 'total' => 'decimal:3',
            'total_base' => 'decimal:3', 'tax_total_base' => 'decimal:3',
            'customer_snapshot' => 'array', 'seller_snapshot' => 'array',
            'issued_at' => 'datetime', 'voided_at' => 'datetime', 'financially_posted_at' => 'datetime',
        ];
    }

    protected function tenantParents(): array
    {
        return ['customer_id' => Customer::class, 'related_document_id' => self::class];
    }

    protected static function booted(): void
    {
        static::updating(function (SalesDocument $d) {
            $wasLocked = $d->getRawOriginal('status') !== DocumentStatus::Draft->value;
            if ($wasLocked && array_diff(array_keys($d->getDirty()), self::MUTABLE_AFTER_ISSUE)) {
                throw new LogicException('Issued documents cannot be changed. Use a credit note, debit note or void.');
            }
        });
        static::deleting(function (SalesDocument $d) {
            if ($d->number !== null) {
                throw new LogicException('Numbered documents are never deleted; void them instead.');
            }
        });
    }

    public function isDraft(): bool
    {
        return $this->status === DocumentStatus::Draft;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    public function related(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_document_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class)->orderBy('line_no');
    }

    /** Allocations settling this invoice / debit note. */
    public function allocationsReceived(): HasMany
    {
        return $this->hasMany(DocumentAllocation::class, 'sales_document_id');
    }

    /** Allocations made by this credit note. */
    public function allocationsMade(): MorphMany
    {
        return $this->morphMany(DocumentAllocation::class, 'allocatable');
    }

    /** Same as allocationsMade() (shared interface with Receipt). */
    public function allocations(): MorphMany
    {
        return $this->allocationsMade();
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /** Amount still owed on an invoice / debit note. */
    public function outstanding(): string
    {
        if (! $this->type->isReceivable() || $this->status === DocumentStatus::Void || $this->isDraft()) {
            return '0.000';
        }

        return Money::round(Money::sub($this->total, Money::add('0', ...$this->allocationsReceived()->pluck('amount')->all())), 3);
    }

    /** Credit note value not yet applied to invoices. */
    public function unapplied(): string
    {
        if ($this->type !== DocumentType::CreditNote || $this->status === DocumentStatus::Void || $this->isDraft()) {
            return '0.000';
        }

        return Money::round(Money::sub($this->total, Money::add('0', ...$this->allocationsMade()->pluck('amount')->all())), 3);
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Draft #'.$this->id;
    }
    public function journalEntry(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Domain\Accounting\Models\JournalEntry::class);
    }
}
