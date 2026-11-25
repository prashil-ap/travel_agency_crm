<?php

namespace App\Domain\Shared\Numbering;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class NumberSequence extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key', 'prefix', 'padding', 'next_number'];

    protected function casts(): array
    {
        return ['padding' => 'integer', 'next_number' => 'integer'];
    }
}
