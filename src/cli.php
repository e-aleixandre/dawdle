<?php

declare(strict_types=1);

namespace Dawdle;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

require __DIR__ . '/build.php';
require __DIR__ . '/report.php';

const VERSION = '0.1.0';

/** @param list<string> $args */
function optionValue(string $key, ?string $value, array &$args): string
{
    $value ??= array_shift($args);
    if ($value === null || $value === '' || str_starts_with($value, '--')) {
        throw new InvalidArgumentException("Missing value for $key.");
    }
    if ($key === '--format' && !in_array($value, ['human', 'json'], true)) {
        throw new InvalidArgumentException('Use --format human or --format json.');
    }
    return $value;
}

function checkOutput(?string $out): void
{
    if ($out !== null && (str_contains($out, '://') || is_link($out) || file_exists($out) || !is_writable(dirname($out)))) {
        throw new InvalidArgumentException('Use a new local --out file in a writable directory.');
    }
}

/** @param array<string, mixed> $document */
function emitJson(array $document, string $format, ?string $out): void
{
    $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    if ($format === 'json') {
        echo $json;
    }
    if ($out !== null) {
        save($out, $json);
    }
}

/**
 * Leading Dawdle options only; the first non-option is the runner.
 *
 * @param list<string> $args
 * @return array{action: 'run'|'build', format: string, out: ?string, min: float, php: ?string, runner: list<string>}
 */
function options(array $args): array
{
    $format = 'human';
    $out = null;
    $min = 10.0;
    $php = null;
    $build = false;
    while ($args && str_starts_with($args[0], '-')) {
        $arg = array_shift($args);
        if ($arg === '--') {
            break;
        }
        $parts = explode('=', $arg, 2);
        $key = $parts[0];
        $value = $parts[1] ?? null;
        rejectWorkerFlag($key);
        if ($key === '--build' && $value === null) {
            $build = true;
            continue;
        }
        if (!in_array($key, ['--format', '--out', '--min-ms', '--php'], true)) {
            throw new InvalidArgumentException("Unknown option $key. Try --help.");
        }
        $value = optionValue($key, $value, $args);
        switch ($key) {
            case '--format':
                $format = $value;
                break;
            case '--out':
                $out = $value;
                break;
            case '--php':
                $php = $value;
                break;
            case '--min-ms':
                if (!is_numeric($value) || (float) $value < 0 || !is_finite((float) $value * 1e6)) {
                    throw new InvalidArgumentException('--min-ms requires a finite non-negative number.');
                }
                $min = (float) $value;
                break;
        }
    }
    if ($build) {
        return ['action' => 'build', 'format' => $format, 'out' => null, 'min' => $min, 'php' => $php, 'runner' => []];
    }
    if ($args) {
        $args = serialRunner($args);
    }
    if (!$args || !is_file($args[0]) || !is_readable($args[0])) {
        throw new InvalidArgumentException('Expected a readable PHP runner, e.g. vendor/bin/phpunit or vendor/bin/pest.');
    }
    checkOutput($out);
    return ['action' => 'run', 'format' => $format, 'out' => $out, 'min' => $min, 'php' => $php, 'runner' => $args];
}

/**
 * bin/dawdle starts this controller with the PHP chosen by --php or PHP_BINARY,
 * and the runner reuses PHP_BINARY. Refuse a controller started by hand with
 * another binary, which would silently run the suite under the wrong PHP.
 */
function checkPhpChoice(?string $php): void
{
    if ($php === null) {
        return;
    }
    $wanted = realpath(str_contains($php, '/') ? $php : executable($php, 'Use --php PATH.'));
    if ($wanted === false || $wanted !== realpath(PHP_BINARY)) {
        throw new InvalidArgumentException('--php must be the PHP that runs Dawdle. Start Dawdle through bin/dawdle, '
            . 'and for a wrapper script pass the real binary (php -r \'echo PHP_BINARY;\').');
    }
}

function rejectWorkerFlag(string $flag): void
{
    if (in_array($flag, ['--parallel', '-p', '--processes', '--functional'], true)) {
        throw new InvalidArgumentException("$flag starts workers. Remove it and run serially: dawdle vendor/bin/pest or dawdle vendor/bin/phpunit.");
    }
    if ($flag === '--process-isolation') {
        throw new InvalidArgumentException('PHPUnit process isolation hides cases in child processes. Remove --process-isolation and run in-process.');
    }
}

/**
 * @param non-empty-list<string> $runner
 * @return non-empty-list<string>
 */
function serialRunner(array $runner): array
{
    $name = strtolower(basename($runner[0]));
    if ($runner[0] === 'php' && isset($runner[1]) && basename($runner[1]) === 'artisan' && ($runner[2] ?? '') === 'test') {
        // "php" is syntax, not a second PHP selection mechanism. --php still wins.
        array_shift($runner);
        $name = 'artisan';
    } elseif (preg_match('/^php[0-9.]*$/', $name)) {
        throw new InvalidArgumentException('Drop the leading php; use dawdle --php PATH vendor/bin/phpunit to choose the binary.');
    }
    if ($name === 'paratest' || $name === 'paratest.php') {
        throw new InvalidArgumentException('ParaTest runs tests in workers. Use the serial runner directly: dawdle vendor/bin/phpunit.');
    }
    if ($name === 'artisan' && ($runner[1] ?? '') !== 'test') {
        throw new InvalidArgumentException('Use php artisan test or run a serial PHPUnit or Pest runner directly.');
    }
    foreach (array_slice($runner, 1) as $arg) {
        if ($arg === '--' && $name !== 'artisan') {
            break;
        }
        rejectWorkerFlag(explode('=', $arg, 2)[0]);
        if ($name === 'artisan' && preg_match('/^-[qvnhV]*p/', $arg)) {
            rejectWorkerFlag('-p'); // Symfony also accepts combined short options, e.g. -vp.
        }
    }
    return $runner;
}

/**
 * Collision invokes PHP_BINARY itself, without forwarding PHP's -d options.
 * Append one private ini to the usual scan list. An empty component means
 * PHP's compiled default; a deliberately empty variable disables it instead.
 *
 * @param non-empty-list<string> $runner
 * @return array{list<string>, array<string, string>}
 */
function launch(array $runner, string $module, string $scratch, bool $json): array
{
    $entry = array_shift($runner);
    $env = ['DAWDLE_PIPE' => '3'] + getenv();
    unset($env['DAWDLE_MODULE'], $env['DAWDLE_ORIGINAL_SCAN'], $env['DAWDLE_PIPE_ID']);
    $ini = "extension=$module";
    if (strtolower(basename($entry)) === 'artisan') {
        if (str_contains($scratch, PATH_SEPARATOR)) {
            throw new RuntimeException('Use a TMPDIR without colons for php artisan test.');
        }
        // Expand at ini load time, never interpolate paths as ini syntax.
        save("$scratch/dawdle.ini", 'extension="${DAWDLE_MODULE}"' . "\n");
        $scan = getenv('PHP_INI_SCAN_DIR');
        $env['PHP_INI_SCAN_DIR'] = ($scan === '' ? '' : $scan . PATH_SEPARATOR) . $scratch;
        $env['DAWDLE_MODULE'] = $module;
        if ($scan !== false) {
            $env['DAWDLE_ORIGINAL_SCAN'] = $scan;
        }
        // Only Artisan sees this -d. It hands off the pipe, never a trace.
        $ini = 'dawdle.artisan=1';
        if ($json || in_array('--without-tty', $runner, true)) {
            // Otherwise Symfony Process can bypass stderr by opening /dev/tty.
            // Collision expects this option immediately after "test".
            $runner = ['test', '--without-tty', ...array_diff(array_slice($runner, 1), ['--without-tty'])];
        }
    }
    return [[PHP_BINARY, '-d', $ini, '-f', $entry, '--', ...$runner], $env];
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

function save(string $path, string $data): void
{
    $stream = @fopen($path, 'xb');
    if (!$stream) {
        throw new RuntimeException('Could not create a new report.');
    }
    $ok = fwrite($stream, $data) === strlen($data);
    if (!fclose($stream) || !$ok) {
        @unlink($path);
        throw new RuntimeException('Could not finish writing the report.');
    }
}

function supportedVersion(int $version): bool
{
    return $version >= 80200 && $version < 80700;
}

/** @param list<string> $args */
function run(array $args): int
{
    if (!$args) {
        readfile(__DIR__ . '/help.txt');
        return 2;
    }
    if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
        readfile(__DIR__ . '/help.txt');
        return 0;
    }
    if (in_array('--version', $args, true)) {
        echo 'Dawdle ', VERSION, "\n";
        return 0;
    }
    if ($args[0] === 'diff') {
        require __DIR__ . '/diff.php';
        require __DIR__ . '/diff-cli.php';
        return runDiff(array_slice($args, 1));
    }
    $opts = options($args);
    if ((PHP_OS_FAMILY !== 'Linux' && !(isMac() && php_uname('m') === 'arm64'))
        || PHP_INT_SIZE !== 8 || !supportedVersion(PHP_VERSION_ID)
        || (PHP_ZTS && PHP_VERSION_ID < 80600)) {
        throw new RuntimeException('Use 64-bit PHP CLI 8.2 to 8.6 on Linux or macOS arm64: non-thread-safe, or ZTS only on PHP 8.6 (single-threaded CLI).');
    }
    checkPhpChoice($opts['php']);
    $build = $opts['action'] === 'build';
    $format = $opts['format'];
    $out = $opts['out'];
    $min = $opts['min'];
    $runner = $opts['runner'];
    $scratch = sys_get_temp_dir() . '/dawdle-' . bin2hex(random_bytes(12));
    if (!@mkdir($scratch, 0700)) {
        throw new RuntimeException('Cannot create a private directory. Check TMPDIR.');
    }
    $mask = umask(0077);
    $rc = 0;
    try {
        $module = modulePath($scratch);
        if ($build) {
            echo str_starts_with($module, "$scratch/") ? "Build OK (no private cache; will rebuild).\n" : "$module\n";
            return 0;
        }
        if (!$runner) {
            throw new InvalidArgumentException('Missing PHP runner.');
        }
        $slow = profilerExtensions();
        if ($slow) {
            fwrite(STDERR, 'Dawdle: warning: ' . implode(' and ', $slow)
                . " is active in the runner and can affect timings. Disable coverage and profiling before measuring.\n");
        }
        // Runner argv and environment never go through a shell; keep the application's umask.
        [$command, $env] = launch($runner, $module, $scratch, $format === 'json');
        $streams = [STDIN, $format === 'json' ? STDERR : STDOUT, STDERR, ['pipe', 'w']];
        umask($mask);
        $started = hrtime(true);
        $child = proc_open($command, $streams, $pipes, null, $env);
        umask(0077);
        if (!is_resource($child)) {
            throw new RuntimeException('Failed to launch the runner.');
        }
        /** @var array<int, resource> $pipes */
        // Drain concurrently. Waiting for the process first would deadlock a full pipe.
        try {
            $doc = readTrace($pipes[3], $min);
        } finally {
            $rc = proc_close($child);
            $elapsed = hrtime(true) - $started;
        }
        $doc['runner_exit'] = $rc;
        $doc['runner_ns'] = $elapsed;
        if ($format === 'json' || $out !== null) {
            $encoded = $doc;
            $encoded['signals'] = (object) $doc['signals'];
            $encoded['files'] = (object) $doc['files'];
            $encoded['totals']['layers_ns'] = (object) $doc['totals']['layers_ns'];
            emitJson($encoded, $format, $out);
        }
        if ($format === 'human') {
            human($doc);
        }
        return $rc;
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if (isset($runner[0]) && basename($runner[0]) === 'artisan' && str_starts_with($message, 'Incomplete report')) {
            $message .= '. If Collision does not launch a supported runner, use vendor/bin/phpunit or vendor/bin/pest directly.';
        }
        fwrite(STDERR, 'Dawdle: ' . $message . "\n");
        return $rc ?: 2;
    } finally {
        umask($mask);
        @unlink("$scratch/dawdle.ini");
        @unlink("$scratch/dawdle.so");
        @rmdir($scratch);
    }
}

try {
    /** @var list<string> $arguments */
    $arguments = $_SERVER['argv'] ?? [];
    exit(run(array_slice($arguments, 1)));
} catch (Throwable $e) {
    fwrite(STDERR, 'Dawdle: ' . $e->getMessage() . "\n");
    exit(2);
}
