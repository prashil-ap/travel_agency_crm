<?php

namespace App\Domain\Modules\Concerns;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;

/**
 * Use on every tenant-panel Filament Resource or Page that belongs to a module.
 * Filament calls canAccess() both to build navigation (so disabled modules are hidden) and
 * on every request/Livewire hydrate (so direct URL access returns 403).
 *
 *   use RequiresModule;
 *   public static function requiredModule(): Module { return Module::Hotels; }
 */
trait RequiresModule
{
    abstract public static function requiredModule(): Module;

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(static::requiredModule()) && parent::canAccess();
    }
}
