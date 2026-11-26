<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Concerns\ValidatesTenantParents;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountMapping extends Model
{
    use BelongsToTenant, ValidatesTenantParents;

    protected $fillable = ['key', 'account_id'];

    protected function tenantParents(): array
    {
        return ['account_id' => Account::class];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
