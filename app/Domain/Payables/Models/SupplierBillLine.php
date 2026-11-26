<?php

namespace App\Domain\Payables\Models;

use App\Domain\Accounting\Models\Account;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierBillLine extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['supplier_bill_id', 'line_no', 'account_id', 'description', 'amount', 'tax_rate_id', 'tax_rate', 'tax_amount', 'line_total'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:3', 'tax_rate' => 'decimal:4', 'tax_amount' => 'decimal:3', 'line_total' => 'decimal:3'];
    }

    protected function tenantParents(): array
    {
        return ['supplier_bill_id' => SupplierBill::class, 'account_id' => Account::class];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
