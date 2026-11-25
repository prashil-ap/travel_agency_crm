<?php

namespace App\Filament\App\Support;

use Locale;

/** ISO 3166-1 alpha-2 country list from PHP intl (no extra package), GCC first. */
final class Countries
{
    private const PRIORITY = ['OM', 'AE', 'SA', 'QA', 'BH', 'KW', 'IN', 'PK', 'BD', 'EG', 'PH', 'LK', 'NP', 'GB', 'US'];

    /** @return array<string, string> */
    public static function options(?string $locale = null): array
    {
        static $cache = [];
        $locale ??= app()->getLocale();

        return $cache[$locale] ??= (function () use ($locale) {
            $all = [];
            foreach (range('A', 'Z') as $a) {
                foreach (range('A', 'Z') as $b) {
                    $code = $a.$b;
                    $name = Locale::getDisplayRegion('und-'.$code, $locale);
                    if ($name !== '' && $name !== $code && ! in_array($code, ['EU', 'EZ', 'UN', 'QO', 'ZZ', 'XA', 'XB', 'XK'], true) && ! str_starts_with($name, 'Unknown')) {
                        $all[$code] = $name;
                    }
                }
            }
            asort($all);
            $top = array_intersect_key($all, array_flip(self::PRIORITY));
            uksort($top, fn ($x, $y) => array_search($x, self::PRIORITY) <=> array_search($y, self::PRIORITY));

            return $top + $all;
        })();
    }

    public static function name(?string $code): ?string
    {
        return $code ? (self::options()[$code] ?? $code) : null;
    }
}
