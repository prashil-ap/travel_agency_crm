<?php

namespace App\Domain\Platform\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanModule extends Model
{
    protected $fillable = ['plan_id', 'module'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
