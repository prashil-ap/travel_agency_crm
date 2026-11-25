<?php

namespace App\Domain\Modules\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Level 2: an organisation's on/off choice for an optional module. */
class TenantModule extends Model
{
    use BelongsToTenant;

    protected $fillable = ['module', 'is_enabled', 'changed_at', 'changed_by'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'changed_at' => 'datetime'];
    }
}
