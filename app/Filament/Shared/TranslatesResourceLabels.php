<?php

namespace App\Filament\Shared;

use Illuminate\Contracts\Support\Htmlable;
use UnitEnum;

/**
 * Passes a resource's English labels through the translator (lang/ar.json), so navigation,
 * page titles, breadcrumbs and buttons follow the user's language. English stays the key.
 */
trait TranslatesResourceLabels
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

    public static function getModelLabel(): string
    {
        return __(parent::getModelLabel());
    }

    public static function getPluralModelLabel(): string
    {
        return __(parent::getPluralModelLabel());
    }
}
