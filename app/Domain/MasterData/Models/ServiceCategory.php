<?php

namespace App\Domain\MasterData\Models;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Sellable service types used on bookings and invoice lines. */
class ServiceCategory extends Model
{
    use BelongsToTenant;

    protected $attributes = ['is_active' => true, 'is_system' => false, 'sort_order' => 0];

    protected $fillable = ['code', 'name', 'module', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['module' => Module::class, 'is_system' => 'boolean', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (ServiceCategory $c) {
            if ($c->is_system && $c->isDirty(['code', 'module'])) {
                throw new \LogicException('Default category codes and modules cannot be changed.');
            }
        });
        static::deleting(function (ServiceCategory $c) {
            if ($c->is_system) {
                throw new \LogicException('Default categories cannot be deleted; deactivate them instead.');
            }
        });
    }

    /** Active categories whose module is enabled for the current tenant. */
    public function scopeAvailable(Builder $query): Builder
    {
        $enabled = array_map(fn (Module $m) => $m->value, app(ModuleAccess::class)->enabledModules());

        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('module')->orWhereIn('module', $enabled))
            ->orderBy('sort_order')->orderBy('name');
    }
}
