<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

class SalesDocumentLine extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = [
        'sales_document_id', 'line_no', 'service_category_id', 'source_type', 'source_id', 'description', 'quantity',
        'unit_price', 'discount_amount', 'tax_rate_id', 'tax_rate', 'line_subtotal', 'tax_amount', 'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3', 'unit_price' => 'decimal:3', 'discount_amount' => 'decimal:3',
            'tax_rate' => 'decimal:4', 'line_subtotal' => 'decimal:3', 'tax_amount' => 'decimal:3', 'line_total' => 'decimal:3',
        ];
    }

    protected function tenantParents(): array
    {
        return ['sales_document_id' => SalesDocument::class, 'service_category_id' => ServiceCategory::class, 'tax_rate_id' => TaxRate::class];
    }

    protected static function booted(): void
    {
        $guard = function (SalesDocumentLine $line) {
            $doc = SalesDocument::find($line->sales_document_id);
            if ($doc && $doc->status !== DocumentStatus::Draft) {
                throw new LogicException('Lines of an issued document cannot be changed.');
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
    }
}
