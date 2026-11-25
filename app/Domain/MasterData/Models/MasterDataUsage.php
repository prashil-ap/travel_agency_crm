<?php

namespace App\Domain\MasterData\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class MasterDataUsage extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'master_data_usage';

    protected $fillable = ['type', 'record_id', 'uses', 'last_used_at'];

    protected function casts(): array
    {
        return ['uses' => 'integer', 'last_used_at' => 'datetime'];
    }
}
