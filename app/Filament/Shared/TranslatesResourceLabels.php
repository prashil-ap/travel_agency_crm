<?php

namespace App\Filament\Shared;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use UnitEnum;

/**
 * Passes a resource's English labels through the translator (lang/ar.json), so navigation,
 * page titles, breadcrumbs and buttons follow the user's language. English stays the key.
 *
 * The singular and the plural are translated SEPARATELY from their English forms: Filament's
 * default plural runs English pluralisation over the (translated) singular, which would turn
 * "عميل" into "عميلs". A resource whose label is dynamic defines `baseModelLabel()` (English).
 */
trait TranslatesResourceLabels
{
    public static function getNavigationLabel(): string|Htmlable
    {
        // Filament's own casing helper, applied to the (already translated) plural.
        return isset(static::$navigationLabel) ? __(static::$navigationLabel) : static::getTitleCasePluralModelLabel();
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $group = parent::getNavigationGroup();

        return is_string($group) ? __($group) : $group;
    }

    public static function getModelLabel(): string
    {
        return __(static::englishModelLabel());
    }

    public static function getPluralModelLabel(): string
    {
        return __(static::$pluralModelLabel ?? Str::plural(static::englishModelLabel()));
    }

    /** The English singular label (translation key). */
    protected static function englishModelLabel(): string
    {
        return method_exists(static::class, 'baseModelLabel') ? static::baseModelLabel() : parent::getModelLabel();
    }
}
