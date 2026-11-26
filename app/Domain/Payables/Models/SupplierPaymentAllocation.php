<?php

namespace App\Domain\Payables\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierPaymentAllocation extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['supplier_payment_id', 'supplier_bill_id', 'amount', 'allocated_on'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:3', 'allocated_on' => 'date'];
    }

    protected function tenantParents(): array
    {
        return ['supplier_payment_id' => SupplierPayment::class, 'supplier_bill_id' => SupplierBill::class];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'supplier_bill_id');
    }
}
