<?php

namespace App\Domain\Accounting\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** open = postable; locked = no posting (can be unlocked with permission); closed = year closed. */
class AccountingPeriod extends Model
{
    use BelongsToTenant;

    protected $attributes = ['status' => 'open'];

    protected $fillable = ['fiscal_year_id', 'name', 'start_date', 'end_date'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'locked_at' => 'datetime'];
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
