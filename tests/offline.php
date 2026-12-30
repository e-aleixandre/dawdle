<?php
declare(strict_types=1);

// Every invocation goes through the real launcher with all build inputs pointing
// at missing paths, so the command must not compile, probe or load the extension.

$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/dawdle-offline-' . bin2hex(random_bytes(6));
if (!mkdir($dir, 0700)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(2);
}

function rmtree(string $p): void
{
    if (is_dir($p) && !is_link($p)) {
        foreach (scandir($p) as $e) {
            if ($e !== '.' && $e !== '..') {
                rmtree("$p/$e");
            }
        }
        rmdir($p);
    } elseif (file_exists($p) || is_link($p)) {
        unlink($p);
    }
}

function check(bool $c, string $m): void
{
    if (!$c) {
        throw new RuntimeException($m);
    }
}

/** @return array{int,string,string} */
function offline(string $command, array $args, array $env = [], ?string $cwd = null): array
{
    global $root, $dir;
    $missing = "$dir/missing";
    $env += [
        'PHP_BINARY' => PHP_BINARY, 'CC' => "$missing/cc", 'PHP_CONFIG' => "$missing/php-config",
        'DAWDLE_SO' => "$missing/dawdle.so", 'TMPDIR' => "$missing/tmp", 'XDG_CACHE_HOME' => "$dir/cache",
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $dir,
    ];
    $p = proc_open([$root . '/bin/dawdle', $command, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? $dir, $env);
    check(is_resource($p), 'proc_open failed');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
}

function fileMetrics(int $wall, int $sql, int $tests = 2): array
{
    return ['tests' => $tests, 'wall_ns' => $wall, 'sql_ops' => $sql];
}

/** A finding seen in one case of tests/A.php unless $examples says otherwise. */
function finding(string $kind, int $ns, array $where = [], ?array $examples = null, string $framework = 'generic'): array
{
    $examples ??= [['file' => 'tests/A.php', 'method' => 'testA', 'case_index' => 1, 'exposed_ns' => $ns]];
    $files = count(array_unique(array_column($examples, 'file')));
    return ['kind' => $kind] + $where + ['exposed_ns' => $ns, 'cases' => count($examples), 'files' => $files,
        'framework' => $framework, 'advice' => 'Look at it.', 'examples' => $examples];
}

/** A valid dawdle/2 report; $totals and $top override defaults. */
function report(array $totals = [], array $top = [], ?array $files = null, ?array $findings = null): array
{
    $totals += [
        'tests' => 4, 'invalid_tests' => 0, 'wall_ns' => 1_000_000_000, 'clipped_tests' => 0,
        'sql_ops' => 100, 'factory_sql_ops' => 10, 'sleeps' => 2, 'gc_calls' => 3, 'kernel_inits' => 1,
        'layers_ns' => ['body' => $totals['wall_ns'] ?? 1_000_000_000],
    ];
    return $top + [
        'schema' => 'dawdle/2', 'php' => '8.3.6', 'runner_exit' => 0, 'runner_ns' => 2_000_000_000,
        'min_ms' => 10.0, 'scope' => 'TestCase::run in the serial runner process', 'partial' => false, 'incomplete_processes' => 0,
        'frameworks' => [], 'totals' => $totals, 'excluded' => [],
        'slowest' => [['file' => 'tests/A.php', 'method' => 'testA', 'case_index' => 1, 'wall_ns' => 500_000_000]],
        'files' => $files ?? ['tests/A.php' => fileMetrics($totals['wall_ns'], $totals['sql_ops'], $totals['tests'])],
        'findings' => $findings ?? [finding('sleep', 20_000_000, ['pattern' => 'fixed', 'site' => 'tests/A.php:9'])],
    ];
}

/** A report of one file that measured CPU. */
function cpuReport(int $wall, int $cpu, int $children = 0): array
{
    $used = ['cpu_ns' => $cpu, 'child_cpu_ns' => $children];
    return report(['wall_ns' => $wall] + $used, [], ['tests/A.php' => fileMetrics($wall, 100, 4) + $used + ['layers_ns' => ['body' => $wall]]]);
}

function with(array $r, array $path, mixed $v): array
{
    $ref = &$r;
    foreach ($path as $k) {
        $ref = &$ref[$k];
    }
    $ref = $v;
    return $r;
}

function write(string $name, array|string $doc): string
{
    global $dir;
    $f = "$dir/$name";
    file_put_contents($f, is_string($doc) ? $doc : json_encode($doc, JSON_THROW_ON_ERROR));
    return $f;
}
