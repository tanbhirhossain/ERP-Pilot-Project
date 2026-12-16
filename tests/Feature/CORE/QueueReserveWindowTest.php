<?php

/**
 * DatabaseQueue uses the connection-wide retry_after, not a per-job property.
 * Every declared job ceiling must fit within that actual reservation window.
 */

use Illuminate\Support\Facades\File;

/**
 * Code lines only — the docblocks here quote `retry_after` and its numbers on purpose.
 *
 * @return array<int, string>
 */
function qrwCode(string $path): string
{
    $code = '';
    $tokens = token_get_all((string) file_get_contents($path));

    foreach ($tokens as $token) {
        if (is_array($token) && in_array($token[0], [T_DOC_COMMENT, T_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

/**
 * @return array<int, string>
 */
function qrwJobFiles(): array
{
    $files = [];

    foreach (['modules', 'app'] as $dir) {
        if (! is_dir(base_path($dir))) {
            continue;
        }

        foreach (File::allFiles(base_path($dir)) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if ($file->getExtension() === 'php' && preg_match('#/(Jobs|Queues)/[A-Za-z0-9]+\.php$#', $path)) {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

it('reserves every queue job for at least as long as its own ceiling', function (): void {
    // The production connection. `sync` has no reservation at all (the job runs inline), so asking it would
    // ask the wrong question in tests.
    $window = (int) config('queue.connections.database.retry_after');
    $offences = [];

    foreach (qrwJobFiles() as $path) {
        $code = qrwCode($path);

        if (! preg_match('/class\s+\w+[^{]*implements[^{]*ShouldQueue/', $code)) {
            continue;
        }

        $timeout = preg_match('/public\s+int\s+\$timeout\s*=\s*(\d+)/', $code, $m) ? (int) $m[1] : null;

        if ($timeout === null || $timeout === 0) {
            continue; // no declared ceiling means the worker's own --timeout governs, which is per-process
        }

        $retryAfter = $window;

        if ($retryAfter < $timeout + 60) {
            $offences[] = sprintf(
                '%s: timeout %ds but reserved for %ds — a job still running at %ds is handed to a second worker',
                str_replace(base_path().'/', '', $path),
                $timeout,
                $retryAfter,
                $retryAfter
            );
        }
    }

    expect($offences)->toBe([], implode("\n", $offences));
})->group('queue');

it('does not let a job rely on --timeout to avoid a double run', function (): void {
    // `--timeout` needs ext-pcntl (absent on a stock Windows PHP, where it silently does nothing), and it
    // *kills* the worker rather than stopping the unit of work. A job whose ceiling is that high must bound
    // its own work — see hrm.sync.budget_seconds — and configure an adequate connection-wide reservation window.
    $window = (int) config('queue.connections.database.retry_after');
    $aboveWithoutOverride = [];

    foreach (qrwJobFiles() as $path) {
        $code = qrwCode($path);

        if (! preg_match('/class\s+\w+[^{]*implements[^{]*ShouldQueue/', $code)) {
            continue;
        }

        $timeout = preg_match('/public\s+int\s+\$timeout\s*=\s*(\d+)/', $code, $m) ? (int) $m[1] : 0;

        if ($timeout + 60 > $window) {
            $aboveWithoutOverride[] = str_replace(base_path().'/', '', $path)." (timeout {$timeout}s > {$window}s reserve)";
        }
    }

    expect($aboveWithoutOverride)->toBe([], "jobs must fit within the actual database connection reserve window:\n".implode("\n", $aboveWithoutOverride));
})->group('queue');
