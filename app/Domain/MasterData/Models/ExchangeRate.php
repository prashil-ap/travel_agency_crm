<?php

namespace App\Domain\MasterData\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dated manual rate: 1 {currency} = {rate} {base_currency}. Transactions copy the rate they used,
 * so later rate edits never change recorded amounts.
 */
class ExchangeRate extends Model
{
    use BelongsToTenant;

    protected $fillable = ['currency', 'base_currency', 'rate', 'effective_date', 'source', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:8', 'effective_date' => 'date'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
