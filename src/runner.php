<?php

declare(strict_types=1);

namespace Dawdle;

use InvalidArgumentException;
use RuntimeException;

require __DIR__ . '/spool.php';

/**
 * @param non-empty-list<string> $runner
 * @return non-empty-list<string>
 */
function normalizeRunner(array $runner): array
{
    $name = strtolower(basename($runner[0]));
    if ($runner[0] === 'php' && isset($runner[1]) && basename($runner[1]) === 'artisan' && ($runner[2] ?? '') === 'test') {
        // "php" is syntax, not a second PHP selection mechanism. --php still wins.
        array_shift($runner);
        $name = 'artisan';
    } elseif (preg_match('/^php[0-9.]*$/', $name)) {
        throw new InvalidArgumentException('Drop the leading php; use dawdle --php PATH vendor/bin/phpunit to choose the binary.');
    }
    if ($name === 'artisan' && ($runner[1] ?? '') !== 'test') {
        throw new InvalidArgumentException('Use php artisan test or run a PHPUnit or Pest runner directly.');
    }
    return $runner;
}

/** @param non-empty-list<string> $runner */
function usesWorkers(array $runner): bool
{
    $name = strtolower(basename($runner[0]));
    if ($name === 'paratest' || $name === 'paratest.php') {
        return true;
    }
    foreach (array_slice($runner, 1) as $arg) {
        if ($arg === '--' && $name !== 'artisan') {
            break;
        }
        $key = explode('=', $arg, 2)[0];
        if (in_array($key, ['--parallel', '-p', '--processes', '--functional', '--process-isolation'], true)
            || ($name === 'artisan' && preg_match('/^-[qvnhV]*p/', $arg))) {
            return true;
        }
    }
    return false;
}

/** Children start their own PHP without the parent's -d options. An empty scan
 * component means the compiled default, an empty variable disables it instead.
 * @param array<string, string> $env
 */
function injectModule(array &$env, string $module, string $scratch): void
{
    if (str_contains($scratch, PATH_SEPARATOR)) {
        throw new RuntimeException('Use a TMPDIR without colons for runners that start PHP children.');
    }
    // Expand at ini load time, never interpolate paths as ini syntax.
    save("$scratch/dawdle.ini", 'extension="${DAWDLE_MODULE}"' . "\n");
    $scan = getenv('PHP_INI_SCAN_DIR');
    $env['PHP_INI_SCAN_DIR'] = ($scan === '' ? '' : $scan . PATH_SEPARATOR) . $scratch;
    $env['DAWDLE_MODULE'] = $module;
    if ($scan !== false) {
        $env['DAWDLE_ORIGINAL_SCAN'] = $scan;
    }
}

/** @param non-empty-list<string> $runner
 * @return array{list<string>, array<string, string>}
 */
function launch(array $runner, string $module, string $scratch, bool $json, bool $workers): array
{
    $entry = array_shift($runner);
    $artisan = strtolower(basename($entry)) === 'artisan';
    $env = getenv();
    unset($env['DAWDLE_MODULE'], $env['DAWDLE_ORIGINAL_SCAN'], $env['DAWDLE_PIPE_ID'], $env['DAWDLE_PIPE'],
        $env['DAWDLE_SPOOL_DIR'], $env['DAWDLE_SPOOL_ID'], $env['DAWDLE_ISOLATION']);
    if ($artisan || $workers) {
        injectModule($env, $module, $scratch);
    }
    $command = [PHP_BINARY];
    if ($workers) {
        $env += createSpool("$scratch/workers");
        if (in_array('--process-isolation', $runner, true)) {
            $env['DAWDLE_ISOLATION'] = '1';
        }
    } else {
        $env['DAWDLE_PIPE'] = '3';
        // Only serial Artisan hands a pipe off to Collision's child.
        $command = [PHP_BINARY, '-d', $artisan ? 'dawdle.artisan=1' : "extension=$module"];
    }
    if ($artisan && ($json || in_array('--without-tty', $runner, true))) {
        // Otherwise Symfony Process can bypass stderr by opening /dev/tty.
        $runner = ['test', '--without-tty', ...array_diff(array_slice($runner, 1), ['--without-tty'])];
    }
    return [[...$command, '-f', $entry, '--', ...$runner], $env];
}

/** @param non-empty-list<string> $runner
 * @return array<string, mixed>
 */
function profile(array $runner, string $module, string $scratch, bool $json, float $min, int $mask, int &$rc): array
{
    $workers = usesWorkers($runner);
    [$command, $env] = launch($runner, $module, $scratch, $json, $workers);
    $streams = [STDIN, $json ? STDERR : STDOUT, STDERR];
    if (!$workers) {
        $streams[] = ['pipe', 'w'];
    }
    umask($mask);
    $started = hrtime(true);
    $child = proc_open($command, $streams, $pipes, null, $env);
    umask(0077);
    if (!is_resource($child)) {
        throw new RuntimeException('Failed to launch the runner.');
    }
    /** @var array<int, resource> $pipes */
    // Drain the serial pipe concurrently. Waiting first would deadlock a full pipe.
    try {
        $doc = $workers ? null : readTrace($pipes[3], $min);
    } finally {
        $rc = proc_close($child);
        $elapsed = hrtime(true) - $started;
    }
    $doc ??= readSpool("$scratch/workers", $min);
    return $doc + ['runner_exit' => $rc, 'runner_ns' => $elapsed];
}
