<?php

use Filament\Facades\Filament;

/**
 * Every enum label, resource label and literal __() key used by the app must have an Arabic entry
 * in lang/ar.json, so adding a status or a screen without its translation fails the build instead
 * of silently showing English to Arabic users. Codes and example values are exempt.
 */
function arabicDictionary(): array
{
    return json_decode(file_get_contents(base_path('lang/ar.json')), true, flags: JSON_THROW_ON_ERROR);
}

const ARABIC_EXEMPT = ['30 kg / 2PC', 'WY101', '910-1234567890']; // example values shown as placeholders

it('has Arabic for every enum label', function () {
    $ar = arabicDictionary();
    $missing = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $code = file_get_contents($file->getPathname());
        if (! str_contains($code, 'TranslatedLabel;') || ! preg_match('/namespace ([^;]+);/', $code, $ns) || ! preg_match('/^enum (\w+)/m', $code, $enum)) {
            continue;
        }
        foreach (($ns[1].'\\'.$enum[1])::cases() as $case) {
            if (! isset($ar[$case->englishLabel()])) {
                $missing[] = $enum[1].': '.$case->englishLabel();
            }
        }
    }
    expect($missing)->toBe([]);
});

it('has Arabic for every resource label and navigation item', function () {
    app()->setLocale('en');
    $ar = arabicDictionary();
    $missing = [];
    foreach (Filament::getPanels() as $panel) {
        foreach ($panel->getResources() as $resource) {
            foreach ([$resource::getModelLabel(), $resource::getPluralModelLabel(), (string) $resource::getNavigationLabel()] as $key) {
                if (! isset($ar[$key])) {
                    $missing[] = class_basename($resource).': '.$key;
                }
            }
        }
    }
    expect(array_values(array_unique($missing)))->toBe([]);
});

it('has Arabic for every literal translation key in code and views', function () {
    $ar = arabicDictionary();
    $missing = [];
    foreach ([app_path(), resource_path('views')] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir)) as $file) {
            if (! str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            preg_match_all("/__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $key) {
                $key = stripslashes($key);
                if (! isset($ar[$key]) && ! in_array($key, ARABIC_EXEMPT, true) && ! str_contains($key, '::')) {
                    $missing[] = $key;
                }
            }
        }
    }
    expect(array_values(array_unique($missing)))->toBe([]);
});

it('translates enum labels and keeps the English source stable', function () {
    $status = \App\Domain\Billing\Enums\DocumentStatus::PartiallyPaid;

    app()->setLocale('en');
    expect($status->label())->toBe('Partially paid')->and($status->englishLabel())->toBe('Partially paid');

    app()->setLocale('ar');
    expect($status->label())->toBe('مدفوع جزئياً')->and($status->englishLabel())->toBe('Partially paid');
    expect(\App\Filament\App\Resources\Customers\CustomerResource::getPluralModelLabel())->toBe('العملاء'); // not "عميلs"
    app()->setLocale('en');
});
