<?php

/**
 * A template attribute that spells `route('x')` without the `:` binding is not a link.
 *
 * Found in a browser: the Cancel link on Brand / COA / Warehouse / Landed Cost create forms went to
 * `/inventory/brands/create/route('inventory.brands.index')` - a literal path that 404s. Nineteen
 * pages across ACCOUNTS, INVENTORY and PURCHASE carried the same one-character omission; the build,
 * ESLint and every server test stayed green because Vue treats an unresolved attribute value as an
 * ordinary string.
 *
 * This scans every .vue file for a literal (unbound) attribute whose whole value is a `route(...)`
 * call. Vue's own `<template>` may contain `route()` in text mustaches (`{{ route(...) }}`) - those
 * are expressions and fine - so only attribute values are matched.
 */

use Tests\Paths;

/** @return list<string> every .vue file under the given roots, sorted, repo-relative */
function trbVueFiles(): array
{
    $files = [];
    foreach (['modules', 'resources/js'] as $root) {
        $dir = base_path($root);
        if (! is_dir($dir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'vue') {
                continue;
            }
            if (str_contains(Paths::relativePath($file->getPathname()), '/node_modules/')) {
                continue;
            }
            $files[] = Paths::relativePath($file->getPathname());
        }
    }
    sort($files);

    return $files;
}

test('no template attribute carries a literal route() call instead of a bound expression', function () {
    $offenders = [];

    foreach (trbVueFiles() as $relative) {
        $source = (string) file_get_contents(base_path($relative));
        $lines = preg_split('/\R/', $source) ?: [];

        foreach ($lines as $index => $line) {
            // attr="route(...)" where attr is not preceded by ':' or 'v-bind:'
            if (! preg_match_all('/(?<!:)(?<![\w-])([A-Za-z][\w-]*)="(route\([^"]*\))"/', $line, $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $offenders[] = $relative.':'.($index + 1).' ['.$match[1].'] '.$match[2];
            }
        }
    }

    expect($offenders)->toBe([]);
});

test('the scanner sees the Vue tree it is supposed to guard', function () {
    $files = trbVueFiles();

    expect(count($files))->toBeGreaterThan(200);
    expect($files)->toContain('modules/CORE/Resources/js/Components/DetailItem.vue');
});
