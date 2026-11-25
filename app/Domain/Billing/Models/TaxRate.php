<?php

namespace App\Domain\Billing\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Configurable tax (e.g. Oman VAT 5%). Lines keep a snapshot of the rate they used. */
class TaxRate extends Model
{
    use BelongsToTenant;

    protected $attributes = ['is_active' => true, 'is_default' => false];

    protected $fillable = ['name', 'code', 'rate', 'is_default', 'is_active'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:4', 'is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    public function label(): string
    {
        return $this->name.' ('.rtrim(rtrim($this->rate, '0'), '.').'%)';
    }
}
