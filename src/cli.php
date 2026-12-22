<?php

declare(strict_types=1);

namespace Dawdle;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

require __DIR__ . '/build.php';
require __DIR__ . '/report.php';
require __DIR__ . '/aggregate.php';
require __DIR__ . '/runner.php';

const VERSION = '0.8.0';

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

/** Indented, so line-based tools and readers that stop early still reach the findings.
 * @param array<string, mixed> $document
 */
function emitJson(array $document, string $format, ?string $out): void
{
    $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) . "\n";
    if ($format === 'json') {
        echo $json;
    }
    if ($out !== null) {
        save($out, $json);
    }
}

/** Preserve JSON objects even when every case has been excluded.
 * @param array<string, mixed> $doc
 */
function emitReport(array $doc, string $format, ?string $out): void
{
    if ($format !== 'json' && $out === null) {
        return;
    }
    $doc['files'] = (object) $doc['files'];
    $doc['totals']['layers_ns'] = (object) $doc['totals']['layers_ns'];
    if (isset($doc['outside'])) {
        $doc['outside']['events'] = (object) $doc['outside']['events'];
    }
    emitJson($doc, $format, $out);
}

/**
 * Leading Dawdle options only; the first non-option is the runner, or with
 * --children any command that starts the test processes.
 *
 * @param list<string> $args
 * @return array{action: 'run'|'build', format: string, out: ?string, min: float, php: ?string, children: bool, runner: list<string>}
 */
function options(array $args): array
{
    $format = 'human';
    $out = null;
    $min = 10.0;
    $php = null;
    $build = $children = false;
    while ($args && str_starts_with($args[0], '-')) {
        $arg = array_shift($args);
        if ($arg === '--') {
            break;
        }
        $parts = explode('=', $arg, 2);
        $key = $parts[0];
        $value = $parts[1] ?? null;
        if ($key === '--build' && $value === null) {
            $build = true;
            continue;
        }
        if ($key === '--children' && $value === null) {
            $children = true;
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
        return ['action' => 'build', 'format' => $format, 'out' => null, 'min' => $min, 'php' => $php, 'children' => false, 'runner' => []];
    }
    if ($children) {
        if (!$args) {
            throw new InvalidArgumentException('Expected a command after --children, e.g. dawdle --children composer test.');
        }
        // A command name is looked up in PATH when it starts, like a shell does; check it before profiling nothing.
        executable($args[0], 'Use a command in PATH or the path of an executable file after --children.');
    } else {
        if ($args) {
            $args = normalizeRunner($args);
        }
        if (!$args) {
            throw new InvalidArgumentException('Expected a readable PHP runner, e.g. vendor/bin/phpunit or vendor/bin/pest. '
                . 'For a script or tool that starts them, use --children.');
        }
        if (!file_exists($args[0])) {
            throw new InvalidArgumentException("Runner not found: {$args[0]}. Check the path or install it. "
                . 'For a script or tool that starts them, use --children.');
        }
        if (!is_file($args[0]) || !is_readable($args[0])) {
            throw new InvalidArgumentException("Expected a readable PHP runner, e.g. vendor/bin/phpunit or vendor/bin/pest: {$args[0]}. "
                . 'For a script or tool that starts them, use --children.');
        }
    }
    checkOutput($out);
    return ['action' => 'run', 'format' => $format, 'out' => $out, 'min' => $min, 'php' => $php, 'children' => $children, 'runner' => $args];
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
    // bin/dawdle has already started this controller with the PHP that --php names.
    $command = match (true) {
        str_starts_with($args[0], '--php=') => array_slice($args, 1),
        $args[0] === '--php' => array_slice($args, 2),
        default => $args,
    };
    if (in_array($command[0] ?? null, ['merge', 'diff'], true)) {
        require __DIR__ . '/input.php';
        if ($command[0] === 'merge') {
            require __DIR__ . '/merge.php';
            require __DIR__ . '/merge-cli.php';
            return runMerge(array_slice($command, 1));
        }
        require __DIR__ . '/diff.php';
        require __DIR__ . '/diff-cli.php';
        return runDiff(array_slice($command, 1));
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
            fwrite(STDERR, profilerWarning($slow));
        }
        $doc = profile($runner, $module, $scratch, $format === 'json', $min, $mask, $rc, $opts['children']);
        // Only the report honors the caller's umask; the spool stays private.
        umask($mask);
        emitReport($doc, $format, $out);
        if ($format === 'human') {
            human($doc);
        }
        if (!$doc['totals']['tests']) {
            // A green runner with only excluded cases must not pass as a profile.
            fwrite(STDERR, "Dawdle: no valid test cases observed; see the excluded cases.\n");
            return $rc ?: 2;
        }
        if ($doc['partial']) {
            // Even when a coordinator hides a dead worker, the profile lacks its cases.
            fwrite(STDERR, "Dawdle: partial report; {$doc['incomplete_processes']} test process(es) stopped before finishing.\n");
            return $rc ?: 2;
        }
        return $rc;
    } catch (Throwable $e) {
        $message = $e->getMessage();
        if (isset($runner[0]) && basename($runner[0]) === 'artisan' && str_starts_with($message, 'No test cases observed')) {
            $message = rtrim($message, '.') . '. If Collision does not launch a supported runner, use vendor/bin/phpunit or vendor/bin/pest directly.';
        }
        if ($opts['children'] && str_starts_with($message, 'No test cases observed')) {
            $message = rtrim($message, '.') . '. With --children, the test processes must run the PHP that runs Dawdle (--php) and keep PHP_INI_SCAN_DIR: not php -n.';
        }
        fwrite(STDERR, 'Dawdle: ' . $message . "\n");
        return $rc ?: 2;
    } finally {
        umask($mask);
        removeSpool("$scratch/spool");
        @unlink("$scratch/dawdle.ini");
        @unlink("$scratch/dawdle.so");
        @rmdir($scratch);
    }
}

if (is_string($_SERVER['SCRIPT_FILENAME'] ?? null) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    try {
        /** @var list<string> $arguments */
        $arguments = $_SERVER['argv'] ?? [];
        exit(run(array_slice($arguments, 1)));
    } catch (Throwable $e) {
        fwrite(STDERR, 'Dawdle: ' . $e->getMessage() . "\n");
        exit(2);
    }
}
