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

/**
 * Xdebug and pcov inflate every timing and shift the layer split. Probe with
 * the runner's own ini, so the answer matches what the runner will load.
 *
 * @return list<string>
 */
function profilerExtensions(): array
{
    $code = '$o=[];'
        . 'if(extension_loaded("xdebug")){$m=function_exists("xdebug_info")?xdebug_info("mode"):explode(",",(string)ini_get("xdebug.mode"));'
        . 'if(array_filter((array)$m,static fn($x)=>!in_array(trim((string)$x),["","off"],true)))$o[]="Xdebug";}'
        . 'if(extension_loaded("pcov")&&filter_var(ini_get("pcov.enabled"),FILTER_VALIDATE_BOOLEAN))$o[]="pcov";'
        . 'echo implode(",",$o);';
    $proc = proc_open([PHP_BINARY, '-r', $code], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [];
    }
    $found = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    return $found ? array_values(array_intersect(['Xdebug', 'pcov'], explode(',', $found))) : [];
}

/** @param non-empty-list<string> $slow */
function profilerWarning(array $slow): string
{
    $both = count($slow) > 1;
    $pcov = 'put pcov.enabled=0 in /some/dir/pcov.ini and run with PHP_INI_SCAN_DIR=:/some/dir (keep the leading colon)';
    $hint = match ($slow) {
        ['Xdebug'] => 'Disable it for this run with XDEBUG_MODE=off before measuring.',
        ['pcov'] => "Disable it before measuring: $pcov.",
        default => "Disable them before measuring: XDEBUG_MODE=off; for pcov, $pcov.",
    };
    return 'Dawdle: warning: ' . implode(' and ', $slow)
        . ($both ? ' are' : ' is') . " active in the runner and can affect timings. $hint\n";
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
    return configuredIsolation($runner);
}

/**
 * The configuration file PHPUnit (and Pest or Collision on top of it) would
 * load: --configuration / -c (a file or a directory), unless
 * --no-configuration, else the first default in the working directory.
 * @param non-empty-list<string> $runner
 */
function phpunitConfiguration(array $runner): ?string
{
    $path = null;
    $artisan = strtolower(basename($runner[0])) === 'artisan';
    $args = array_slice($runner, 1);
    while (($arg = array_shift($args)) !== null) {
        if ($arg === '--' && !$artisan) {
            break;
        }
        if ($arg === '--no-configuration') {
            return null;
        }
        if ($arg === '-c' || $arg === '--configuration') {
            $path = array_shift($args);
        } elseif (str_starts_with($arg, '--configuration=')) {
            $path = substr($arg, strlen('--configuration='));
        }
    }
    if ($path !== null && !is_dir($path)) {
        return $path;
    }
    foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $default) {
        $candidate = ($path ?? '.') . "/$default";
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/**
 * PHPUnit isolates every test when the root element sets processIsolation to
 * "true" (case-insensitive). The CLI runs with php -n, where DOM may be
 * missing, so read only the first start tag after comments and declarations.
 * @param non-empty-list<string> $runner
 */
function configuredIsolation(array $runner): bool
{
    $path = phpunitConfiguration($runner);
    $xml = $path !== null && is_file($path) ? @file_get_contents($path, length: 1 << 20) : false;
    if ($xml === false) {
        return false;
    }
    $xml = (string) preg_replace('/<!--.*?-->/s', '', $xml);
    if (!preg_match('/<(?![?!])[\w.:-]+((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $xml, $root)) {
        return false;
    }
    // Consume whole attributes, so a name inside another value never matches.
    preg_match_all('/([\w.:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $root[1], $attributes, PREG_SET_ORDER);
    foreach ($attributes as $attribute) {
        if ($attribute[1] === 'processIsolation') {
            return strtolower($attribute[3] ?? $attribute[2] ?? '') === 'true';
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

/**
 * Every mode writes to a private spool. A serial runner loads the module with
 * -d and starts its children clean. Workers, isolated children and Collision's
 * runner child are PHP children of the command, so they load it through the
 * ini scan list; DAWDLE_SERIAL_DEPTH tells the module which generation runs
 * the cases in serial mode. With --children the command is not PHP: it runs
 * as given, and every PHP below it loads the module, but only the processes
 * that run cases write a trace.
 * @param non-empty-list<string> $runner
 * @return array{list<string>, array<string, string>}
 */
function launch(array $runner, string $module, string $scratch, bool $json, bool $workers, bool $children): array
{
    $env = getenv();
    unset($env['DAWDLE_MODULE'], $env['DAWDLE_ORIGINAL_SCAN'], $env['DAWDLE_SPOOL_DIR'], $env['DAWDLE_SPOOL_ID'],
        $env['DAWDLE_SERIAL_DEPTH']);
    $env += createSpool("$scratch/spool");
    if ($children) {
        injectModule($env, $module, $scratch);
        return [$runner, $env];
    }
    $entry = array_shift($runner);
    $artisan = strtolower(basename($entry)) === 'artisan';
    $command = [PHP_BINARY];
    if ($artisan || $workers) {
        injectModule($env, $module, $scratch);
    } else {
        $command = [PHP_BINARY, '-d', "extension=$module"];
    }
    if (!$workers) {
        $env['DAWDLE_SERIAL_DEPTH'] = $artisan ? '1' : '0';
    }
    if ($artisan && ($json || in_array('--without-tty', $runner, true))) {
        // Otherwise Symfony Process can bypass stderr by opening /dev/tty.
        $runner = ['test', '--without-tty', ...array_diff(array_slice($runner, 1), ['--without-tty'])];
    }
    return [[...$command, '-f', $entry, '--', ...$runner], $env];
}

/**
 * CI cancellations, timeouts and Ctrl-C signal the whole process group. Outlive
 * the runner, which receives the signal itself, to report the cases it
 * completed. Caught signals reset to their default action in the runner.
 */
function outliveInterrupts(): void
{
    if (!extension_loaded('pcntl') && function_exists('dl')) {
        // bin/dawdle starts PHP with -n, which skips a shared pcntl module.
        @dl('pcntl.' . PHP_SHLIB_SUFFIX);
    }
    if (function_exists('pcntl_signal')) {
        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, static function (): void {
            });
        }
    }
}

/**
 * Wait for the runner and return its exit status (the signal number if it was
 * killed), like proc_close. With pcntl, a signal sent only to the controller
 * is forwarded, so it cannot be ignored while the runner keeps going.
 * @param resource $child
 */
function waitRunner($child): int
{
    if (!function_exists('pcntl_waitpid')) {
        return proc_close($child);
    }
    // This reaps a runner that has already ended: only $state has its status
    // then, and its PID is no longer safe to signal.
    $state = proc_get_status($child);
    $rc = $state['signaled'] ? $state['termsig'] : $state['exitcode'];
    if ($state['running']) {
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            // Without SA_RESTART a signal interrupts the wait, so the handler runs.
            pcntl_signal($signal, static fn(int $signo): bool => proc_terminate($child, $signo), false);
        }
        do {
            $waited = pcntl_waitpid($state['pid'], $status);
        } while ($waited === -1 && pcntl_get_last_error() === PCNTL_EINTR);
        if ($waited === $state['pid']) {
            $rc = (int) (pcntl_wifexited($status) ? pcntl_wexitstatus($status) : pcntl_wtermsig($status));
        }
    }
    // Restore the defaults so Ctrl-C still works during the analysis.
    foreach ([SIGINT, SIGTERM] as $signal) {
        pcntl_signal($signal, SIG_DFL);
    }
    proc_close($child);
    if ($rc < 0) {
        throw new RuntimeException('Lost track of the runner process.');
    }
    return $rc;
}

/** @param non-empty-list<string> $runner
 * @return array<string, mixed>
 */
function profile(array $runner, string $module, string $scratch, bool $json, float $min, int $mask, int &$rc, bool $children): array
{
    $workers = $children || usesWorkers($runner);
    [$command, $env] = launch($runner, $module, $scratch, $json, $workers, $children);
    outliveInterrupts();
    umask($mask);
    $started = hrtime(true);
    // No pipes: a descendant that outlives the runner cannot hold Dawdle open.
    $child = proc_open($command, [STDIN, $json ? STDERR : STDOUT, STDERR], $pipes, null, $env);
    umask(0077);
    if (!is_resource($child)) {
        throw new RuntimeException('Failed to launch the runner.');
    }
    $rc = waitRunner($child);
    $elapsed = hrtime(true) - $started;
    $report = readSpool("$scratch/spool", $min, serial: !$workers, project: getcwd() ?: null);
    // The outcome of the run belongs with the envelope, ahead of the findings.
    return ['schema' => $report['schema'], 'php' => $report['php'], 'runner_exit' => $rc, 'runner_ns' => $elapsed] + $report;
}
