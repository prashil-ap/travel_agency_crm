<?php

/**
 * Filament injects closure arguments by NAME. A search / label callback whose parameter is not
 * named as Filament expects (e.g. `fn (string $s)`) throws BindingResolutionException at runtime
 * the moment a user types in the field — invisible to tests that never search. This guard scans the
 * code for those callbacks and checks their parameter names.
 */
it('names Select search and label closure parameters the way Filament injects them', function () {
    $allowed = [
        'getSearchResultsUsing' => ['search'],
        'getOptionLabelUsing' => ['value'],
        'getOptionLabelsUsing' => ['values'],
        'getOptionLabelFromRecordUsing' => ['record'],
    ];
    $offenders = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app'));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $code = file_get_contents($file->getPathname());
        foreach ($allowed as $method => $names) {
            preg_match_all('/->'.$method.'\(\s*(?:static\s+)?(?:fn|function)\s*\(([^)]*)\)/', $code, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as [$params, $offset]) {
                preg_match_all('/\$(\w+)/', $params, $p);
                foreach ($p[1] as $name) {
                    if (! in_array($name, $names, true)) {
                        $line = substr_count(substr($code, 0, $offset), "\n") + 1;
                        $offenders[] = str_replace(dirname(__DIR__, 2).DIRECTORY_SEPARATOR, '', $file->getPathname()).":{$line} {$method}(\${$name}) — use \$".$names[0];
                    }
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
