<?php

namespace App\Filament\Shared;

use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/** Same as TranslatesResourceLabels, for custom (non-resource) pages. */
trait TranslatesPageLabels
{
    public static function getNavigationLabel(): string|Htmlable
    {
        return __((string) parent::getNavigationLabel());
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $group = parent::getNavigationGroup();

        return is_string($group) ? __($group) : $group;
    }

    public function getTitle(): string|Htmlable
    {
        return __((string) parent::getTitle());
    }
}
