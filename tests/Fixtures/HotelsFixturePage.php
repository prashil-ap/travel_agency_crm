<?php

namespace Tests\Fixtures;

use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use Filament\Pages\Page;

/** Stand-in for a module page, used to test RequiresModule without a real module UI. */
class HotelsFixturePage extends Page
{
    use RequiresModule;

    public static function requiredModule(): Module
    {
        return Module::Hotels;
    }
}
