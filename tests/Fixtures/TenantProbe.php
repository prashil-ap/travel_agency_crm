<?php

namespace Tests\Fixtures;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class TenantProbe extends Model
{
    use BelongsToTenant;

    protected $fillable = ['code', 'name', 'tenant_id'];
}
