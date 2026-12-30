<?php

declare(strict_types=1);

namespace Dawdle;

use RuntimeException;

require __DIR__ . '/shard.php';

/** Longest processing time first. Aggregate already orders files by descending
 * case time. Break equal loads by bucket number for reproducible plans.
 * @param array<string, array<string, mixed>> $files
 * @param positive-int $count
 * @return array<string, mixed>
 */
function rebalance(array $files, int $count): array
{
    $queue = new \SplPriorityQueue();
    $buckets = array_fill(0, $count, ['wall_ns' => 0, 'files' => []]);
    for ($i = 0; $i < $count; ++$i) {
        $queue->insert($i, [0, -$i]);
    }
    $max = 0;
    foreach ($files as $path => $metrics) {
        /** @var int $i */
        $i = $queue->extract();
        $buckets[$i]['wall_ns'] += $metrics['wall_ns'];
        $buckets[$i]['files'][] = $path;
        $max = max($max, $buckets[$i]['wall_ns']);
        $queue->insert($i, [-$buckets[$i]['wall_ns'], -$i]);
    }
    return ['basis' => 'LPT estimate by file wall_ns, not a guarantee', 'buckets' => $buckets,
        'estimated_max_ns' => $max];
}

/** @param non-empty-list<array<string, mixed>> $units
 * @return array<string, mixed>
 */
function criticalPath(array $units): array
{
    $times = array_map(static fn(array $unit): int => $unit['runner_ns'], $units);
    $sum = array_sum($times);
    $max = max($times);
    $mean = $sum / count($units);
    $slowest = array_search($max, $times, true);
    foreach ($units as $i => $unit) {
        $units[$i]['is_critical_path'] = $unit['runner_ns'] === $max;
    }
    return ['units' => count($units), 'sum_runner_ns' => $sum, 'critical_path_ns' => $max,
        'mean_unit_ns' => $mean, 'median_unit_ns' => median($times), 'imbalance_ratio' => $mean ? $max / $mean : null,
        'straggler' => $units[$slowest]['name'], 'straggler_unit' => $slowest + 1, 'units_summary' => $units];
}

/** @param non-empty-list<string> $paths
 * @param positive-int $buckets
 * @return array<string, mixed>
 */
function mergeReports(array $paths, int $buckets): array
{
    $aggregate = new Aggregate();
    $units = $warnings = $cpu = [];
    $exit = $incomplete = 0;
    // Bound each summand so sums remain integers, including on malformed input.
    $limit = intdiv(PHP_INT_MAX, count($paths));
    foreach ($paths as $i => $path) {
        $id = $i + 1;
        $doc = readReport($path, "shard $id");
        if ($doc->runner_ns > $limit) {
            throw new RuntimeException("Shard $id: runner_ns out of range.");
        }
        if ($doc->incomplete_processes > $limit) {
            throw new RuntimeException("Shard $id: incomplete_processes out of range.");
        }
        $aggregate->append(shardData($doc, $limit));
        $unit = runInfo($doc) + ['name' => basename($path), 'runner_ns' => $doc->runner_ns, 'wall_ns' => $doc->totals->wall_ns];
        $units[] = $unit;
        if ($doc->totals->tests) {
            $cpu[isset($doc->totals->cpu_ns) ? 'measured' : 'missing'][] = $id;
        }
        $exit = $exit ?: $doc->runner_exit;
        $incomplete += $doc->incomplete_processes;
        foreach (['runner_exit', 'incomplete_processes', 'invalid_tests', 'clipped_tests'] as $key) {
            if ($unit[$key]) {
                $warnings[] = "Shard $id: $key = $unit[$key].";
            }
        }
    }
    $versions = array_unique(array_column($units, 'php'));
    if (count($versions) > 1) {
        $warnings[] = 'PHP versions differ across shards.';
    }
    $dawdle = array_column($units, 'dawdle_version');
    if (versionsDiffer($dawdle)) {
        $warnings[] = 'Dawdle versions differ across shards (' . implode(', ', array_unique($dawdle)) . '): the same time can be in another layer or finding.';
        $dawdle = ['mixed'];
    }
    if (isset($cpu['measured'], $cpu['missing'])) {
        $warnings[] = 'CPU time left out: not measured in shard ' . implode(', ', $cpu['missing']) . '.';
    }
    $thresholds = array_map(static fn(array $unit): float => $unit['min_ms'], $units);
    $min = max($thresholds);
    if (min($thresholds) < $min) {
        $warnings[] = 'Different min_ms thresholds; keeping findings at the highest threshold only.';
    }
    $summary = $aggregate->summary($min * 1e6);
    $pipeline = criticalPath($units);
    $pipeline['lpt'] = rebalance($summary['files'], $buckets);
    return ['schema' => SCHEMA, 'dawdle_version' => $dawdle[0], 'php' => count($versions) === 1 ? $versions[0] : 'mixed',
        'scope' => 'Sum of shard case times; runner_ns is the longest runner, assuming simultaneous starts',
        'runner_ns' => $pipeline['critical_path_ns'], 'runner_exit' => $exit, 'min_ms' => $min,
        'partial' => $incomplete > 0, 'incomplete_processes' => $incomplete, 'warnings' => $warnings]
        + keysInOrder($summary, ['frameworks', 'database_drivers', 'totals', 'outside', 'excluded', 'findings']) + ['pipeline' => $pipeline] + $summary;
}
