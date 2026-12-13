<?php

declare(strict_types=1);

namespace Dawdle;

use RuntimeException;
use stdClass;

/** Only numeric metric trees belong in the additive accumulator.
 * @return array<string, mixed>
 */
function shardMetrics(stdClass $metrics, int $limit): array
{
    $result = [];
    foreach ((array) $metrics as $key => $value) {
        if ($value instanceof stdClass) {
            $result[$key] = shardMetrics($value, $limit);
        } elseif (is_int($value) && ($value >= 0 || $key === 'mem_retained_bytes') && abs($value) <= $limit) {
            $result[$key] = $value;
        } else {
            throw new RuntimeException('Invalid shard metric: expected an integer in range.');
        }
    }
    if (isset($result['layers_ns']) && (!is_array($result['layers_ns'])
        || array_sum($result['layers_ns']) !== ($result['wall_ns'] ?? null))) {
        throw new RuntimeException('Invalid shard: exclusive layers must sum to wall_ns.');
    }
    return $result;
}

/** Keep typed report evidence, not arbitrary annotations from CI artifacts.
 * @return array<string, mixed>
 */
function shardEntry(stdClass $entry): array
{
    $result = [];
    foreach ((array) $entry as $key => $value) {
        if (is_int($value) || is_bool($value) || is_float($value)
            || in_array($key, ['file', 'method', 'reason', 'scope', 'phase', 'pattern', 'first_site',
                'first_nonfactory_hash_site', 'recommendation', 'events', 'by_class', 'collectors'], true)) {
            $result[$key] = $value;
        }
    }
    return $result;
}

/** @return array<string, mixed> */
function shardData(stdClass $doc, int $limit): array
{
    $files = $signals = [];
    foreach ($doc->files as $path => $file) {
        $files[$path] = shardMetrics($file, $limit);
    }
    foreach ($doc->signals as $kind => $entries) {
        $signals[$kind] = array_map(shardEntry(...), $entries);
    }
    return ['totals' => shardMetrics($doc->totals, $limit), 'files' => $files, 'signals' => $signals,
        'excluded' => array_map(shardEntry(...), $doc->excluded), 'slowest' => array_map(shardEntry(...), $doc->slowest)];
}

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
    $units = $warnings = [];
    $exit = 0;
    // Bound each summand so sums remain integers, including on malformed input.
    $limit = intdiv(PHP_INT_MAX, count($paths));
    foreach ($paths as $i => $path) {
        $id = $i + 1;
        $doc = readReport($path, "shard $id");
        if ($doc->runner_ns > $limit) {
            throw new RuntimeException("Shard $id: runner_ns out of range.");
        }
        $aggregate->append(shardData($doc, $limit));
        $unit = runInfo($doc) + ['name' => basename($path), 'runner_ns' => $doc->runner_ns, 'wall_ns' => $doc->totals->wall_ns];
        $units[] = $unit;
        $exit = $exit ?: $doc->runner_exit;
        foreach (['runner_exit', 'invalid_tests', 'clipped_tests'] as $key) {
            if ($unit[$key]) {
                $warnings[] = "Shard $id: $key = $unit[$key].";
            }
        }
    }
    $summary = $aggregate->summary();
    $versions = array_unique(array_column($units, 'php'));
    if (count($versions) > 1) {
        $warnings[] = 'PHP versions differ across shards.';
    }
    $thresholds = array_map(static fn(array $unit): float => $unit['min_ms'], $units);
    $min = max($thresholds);
    if (min($thresholds) < $min) {
        $warnings[] = 'Different min_ms thresholds; keeping signals at the highest threshold only.';
        foreach ($summary['signals'] as $kind => $entries) {
            $summary['signals'][$kind] = array_values(array_filter($entries, static fn(array $e): bool => $e['exposed_ns'] >= $min * 1e6));
        }
    }
    $pipeline = criticalPath($units);
    $pipeline['lpt'] = rebalance($summary['files'], $buckets);
    return ['schema' => SCHEMA, 'php' => count($versions) === 1 ? $versions[0] : 'mixed',
        'scope' => 'Sum of shard case times; runner_ns is the longest runner, assuming simultaneous starts',
        'runner_ns' => $pipeline['critical_path_ns'], 'runner_exit' => $exit, 'min_ms' => $min,
        'warnings' => $warnings, 'pipeline' => $pipeline] + $summary;
}
