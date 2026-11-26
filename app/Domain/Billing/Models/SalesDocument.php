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
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Add the allocated totals as columns in the SAME query (no per-row lookups):
     *   allocated_total – payments/credits applied TO this document (invoices, debit notes)
     *   applied_total   – value this document applied to others (credit notes)
     * outstanding() / unapplied() use them when present.
     */
    public function scopeWithAllocationTotals(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->getTable().'.*');
        }

        return $query
            ->selectSub(DocumentAllocation::query()->withoutGlobalScopes()->selectRaw('COALESCE(SUM(amount), 0)')
                ->whereColumn('document_allocations.sales_document_id', 'sales_documents.id'), 'allocated_total')
            ->selectSub(DocumentAllocation::query()->withoutGlobalScopes()->selectRaw('COALESCE(SUM(amount), 0)')
                ->where('allocatable_type', $this->getMorphClass())->whereColumn('document_allocations.allocatable_id', 'sales_documents.id'), 'applied_total');
    }

    /** Amount still owed on an invoice / debit note. */
    public function outstanding(): string
    {
        if (! $this->type->isReceivable() || $this->status === DocumentStatus::Void || $this->isDraft()) {
            return '0.000';
        }

        return Money::round(Money::sub($this->total, $this->allocatedTotal('allocated_total', 'allocationsReceived')), 3);
    }

    /** Credit note value not yet applied to invoices. */
    public function unapplied(): string
    {
        if ($this->type !== DocumentType::CreditNote || $this->status === DocumentStatus::Void || $this->isDraft()) {
            return '0.000';
        }

        return Money::round(Money::sub($this->total, $this->allocatedTotal('applied_total', 'allocationsMade')), 3);
    }

    /**
     * Σ outstanding (or unapplied, for credit notes) in BASE currency over a query, computed by the
     * database in one statement: Σ (total − allocated) × document rate. MySQL DECIMAL arithmetic is
     * exact, so no floating point is involved. $applied = true uses value applied *by* the document.
     */
    public static function sumOpenBase(Builder $query, bool $applied = false): string
    {
        $allocated = $applied
            ? "(SELECT COALESCE(SUM(a.amount), 0) FROM document_allocations a WHERE a.allocatable_type = '".addslashes((new static)->getMorphClass())."' AND a.allocatable_id = sales_documents.id)"
            : '(SELECT COALESCE(SUM(a.amount), 0) FROM document_allocations a WHERE a.sales_document_id = sales_documents.id)';
        $value = (clone $query)->toBase()->selectRaw("COALESCE(SUM((sales_documents.total - {$allocated}) * sales_documents.exchange_rate), 0) AS s")->value('s');

        return Money::round((string) $value, 3);
    }

    /** Pre-selected aggregate → loaded relation → one query (in that order of preference). */
    private function allocatedTotal(string $column, string $relation): string
    {
        if (array_key_exists($column, $this->attributes)) {
            return (string) $this->attributes[$column];
        }
        $rows = $this->relationLoaded($relation) ? $this->getRelation($relation) : $this->{$relation}()->get(['amount']);

        return Money::add('0', ...$rows->pluck('amount')->all());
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
