<?php

declare(strict_types=1);

/** Run from a working test project. This executes the selected suite many times. */
$cycles = (int) (getenv('DAWDLE_CYCLES') ?: '1');
$runner = array_slice($argv, 1);
if (!$runner || !is_file($runner[0]) || $cycles < 1) {
    fwrite(STDERR, "Usage: [DAWDLE_CYCLES=n] php compare.php vendor/bin/phpunit [args ...]\n");
    exit(2);
}
$cli = dirname(__DIR__) . '/bin/dawdle';
// Compilation must not contaminate the timing, so build the module first.
$warm = proc_open([$cli, '--build'], [STDIN, ['pipe', 'w'], STDERR], $pipes);
if (!$warm || !is_file(trim(stream_get_contents($pipes[1]))) || proc_close($warm) !== 0) {
    throw new RuntimeException('A cached build is required before benchmarking');
}
$dir = sys_get_temp_dir() . '/dawdle-bench-' . bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot create temporary benchmark directory');
}
$xml = "$dir/junit.xml";
$report = "$dir/profile.json";
$manifest = null;
$commands = ['A' => [PHP_BINARY], 'C' => [$cli, '--out', $report]];

function cpu(): float
{
    $t = getrusage(1);
    return $t['ru_utime.tv_sec'] + $t['ru_stime.tv_sec'] + ($t['ru_utime.tv_usec'] + $t['ru_stime.tv_usec']) / 1e6;
}

try {
    // A = plain runner, C = runner under Dawdle. ACCA blocks give
    // each condition the same mean position.
    $order = str_repeat('ACCA', $cycles);
    foreach (str_split($order) as $index => $condition) {
        $cmd = [...$commands[$condition], ...$runner, '--log-junit', $xml];
        $before = cpu();
        $start = hrtime(true);
        $proc = proc_open($cmd, [STDIN, ['file', '/dev/null', 'w'], STDERR], $pipes);
        if (!$proc || proc_close($proc) !== 0) {
            throw new RuntimeException("Condition $condition failed; run the runner separately first");
        }
        $row = ['condition' => $condition, 'run' => $index + 1, 'wall_s' => (hrtime(true) - $start) / 1e9,
            'cpu_s' => round(cpu() - $before, 6), 'assertions' => 0];
        $cases = [];
        $junit = 0.0;
        foreach (simplexml_load_file($xml, options: LIBXML_NONET)->xpath('//testcase') as $case) {
            if (isset($case->failure) || isset($case->error) || isset($case->skipped)) {
                throw new RuntimeException('Expected an entirely green suite');
            }
            $cases[] = [(string) $case['class'], (string) $case['name'], (int) $case['assertions']];
            $row['assertions'] += (int) $case['assertions'];
            $junit += (float) $case['time'];
        }
        $row['junit_s'] = round($junit, 6);
        $row['tests'] = count($cases);
        $row['manifest'] = hash('sha256', json_encode($cases, JSON_THROW_ON_ERROR));
        $manifest ??= $row['manifest'];
        if (!$cases || $row['manifest'] !== $manifest) {
            throw new RuntimeException('Case or assertion drift');
        }
        if ($condition !== 'A') {
            $doc = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
            $t = $doc['totals'];
            if ($doc['runner_exit'] || $t['tests'] !== count($cases) || $t['clipped_tests']
                || array_sum($t['layers_ns']) !== $t['wall_ns']) {
                throw new RuntimeException('Incomplete profiler coverage');
            }
            $byFile = [];
            foreach ($doc['files'] as $file => $stats) {
                $byFile[$file] = $stats['tests'];
            }
            ksort($byFile);
            $row['files_hash'] = hash('sha256', json_encode($byFile, JSON_THROW_ON_ERROR));
            $row['calls'] = array_map(static fn(array $e): int => $e['calls'], $t['events']);
            $row['counters'] = array_filter($t, static fn($k) => is_int($t[$k]) && !str_ends_with($k, '_ns'), ARRAY_FILTER_USE_KEY);
            unlink($report);
        }
        unlink($xml);
        echo json_encode($row, JSON_THROW_ON_ERROR), "\n";
    }
} finally {
    @unlink($report);
    @unlink($xml);
    @rmdir($dir);
}
