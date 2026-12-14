<?php

declare(strict_types=1);

namespace Dawdle;

use stdClass;

const DIFF_THRESHOLDS = [
    'max_wall_pct' => 15, 'min_wall_delta_ms' => 100,
    'max_sql_pct' => 10, 'min_sql_delta' => 20,
];

/** @return array{base:int, head:int, delta:int, pct:?float} */
function change(int $base, int $head): array
{
    $delta = $head - $base;
    return ['base' => $base, 'head' => $head, 'delta' => $delta, 'pct' => $base ? 100 * $delta / $base : null];
}

/** @return list<string> */
function comparisonWarnings(stdClass $base, stdClass $head): array
{
    $a = runInfo($base);
    $b = runInfo($head);
    $warnings = [];
    if ($base->scope !== $head->scope) {
        $warnings[] = 'Report scopes differ; runner and case times may not be comparable.';
    } elseif (($base->workers ?? null) !== ($head->workers ?? null)) {
        $warnings[] = 'Different numbers of observed test processes.';
    }
    foreach (['runner_exit' => 'runner did not succeed', 'incomplete_processes' => 'partial report',
        'invalid_tests' => 'cases excluded',
        'clipped_tests' => 'counters clipped'] as $key => $reason) {
        if ($a[$key] || $b[$key]) {
            $warnings[] = "$key: $a[$key] -> $b[$key] ($reason).";
        }
    }
    if ($a['tests'] !== $b['tests']) {
        $warnings[] = "totals.tests: $a[tests] -> $b[tests] (different valid case counts).";
    } else {
        foreach ($base->files as $path => $file) {
            if ($file->tests !== ($head->files->$path->tests ?? null)) {
                $warnings[] = 'Case counts by file differ; check the test selection.';
                break;
            }
        }
    }
    if ($a['php'] !== $b['php']) {
        $warnings[] = "PHP version differs: $a[php] -> $b[php].";
    }
    if ((float) $a['min_ms'] !== (float) $b['min_ms']) {
        $warnings[] = "min_ms: $a[min_ms] -> $b[min_ms] (different signal thresholds).";
    }
    return $warnings;
}

/**
 * Case indices shift between runs. Dataset values are deliberately absent;
 * compare peaks for the same method rather than pairing unrelated invocations.
 * @return list<array<string, mixed>>
 */
function signalChanges(stdClass $base, stdClass $head): array
{
    $peaks = [];
    foreach (['base' => $base, 'head' => $head] as $side => $signals) {
        foreach ((array) $signals as $kind => $entries) {
            foreach ($entries as $entry) {
                $key = json_encode([$kind, $entry->file, $entry->method], JSON_THROW_ON_ERROR);
                $peaks[$key] ??= ['kind' => (string) $kind, 'file' => $entry->file, 'method' => $entry->method];
                $peaks[$key][$side] = max($peaks[$key][$side] ?? 0, $entry->exposed_ns);
            }
        }
    }
    $changes = [];
    foreach ($peaks as $peak) {
        $time = change($peak['base'] ?? 0, $peak['head'] ?? 0);
        if (!isset($peak['base'])) {
            $status = 'new';
        } elseif (!isset($peak['head'])) {
            $status = 'resolved';
        } elseif (abs($time['delta']) < 10_000_000 || abs($time['delta']) * 5 < $time['base']) {
            continue;
        } else {
            $status = $time['delta'] > 0 ? 'increased' : 'decreased';
        }
        unset($peak['base'], $peak['head']);
        $changes[] = $peak + ['status' => $status, 'exposed_ns' => $time];
    }
    usort($changes, static fn(array $a, array $b): int => abs($b['exposed_ns']['delta']) <=> abs($a['exposed_ns']['delta']));
    return $changes;
}

/**
 * @param array<string, int|float> $thresholds
 * @return array<string, mixed>
 */
function compareReports(stdClass $base, stdClass $head, array $thresholds): array
{
    $totals = ['runner_ns' => change($base->runner_ns, $head->runner_ns)];
    foreach (['wall_ns', ...ACTIVITY_COUNTERS] as $key) {
        $totals[$key] = change($base->totals->$key, $head->totals->$key);
    }
    // Reports before 0.2.1 and merged shards carry no outside block.
    $outside = [$base->outside->wall_ns ?? null, $head->outside->wall_ns ?? null];
    if (counter($outside[0]) && counter($outside[1])) {
        $totals['outside_ns'] = change(...$outside);
    }
    $regressions = [];
    foreach (['wall_ns' => [$thresholds['max_wall_pct'], $thresholds['min_wall_delta_ms'] * 1e6],
        'sql_ops' => [$thresholds['max_sql_pct'], $thresholds['min_sql_delta']]] as $key => [$max, $min]) {
        $c = $totals[$key];
        if ($c['delta'] > 0 && $c['delta'] >= $min && ($c['pct'] === null || $c['pct'] > $max)) {
            $regressions[] = $key;
        }
    }
    $layers = $files = [];
    $a = (array) $base->totals->layers_ns;
    $b = (array) $head->totals->layers_ns;
    foreach ($a + $b as $key => $_) {
        $layers[$key] = change($a[$key] ?? 0, $b[$key] ?? 0);
    }
    foreach ((array) $base->files + (array) $head->files as $path => $_) {
        $before = $base->files->$path ?? null;
        $after = $head->files->$path ?? null;
        $files[$path] = [
            'status' => !$before ? 'added' : (!$after ? 'removed' : 'matched'),
            'wall_ns' => change($before->wall_ns ?? 0, $after->wall_ns ?? 0),
            'sql_ops' => change($before->sql_ops ?? 0, $after->sql_ops ?? 0),
        ];
    }
    return [
        'schema' => 'dawdle-diff/1', 'base' => runInfo($base), 'head' => runInfo($head),
        'warnings' => comparisonWarnings($base, $head), 'thresholds' => $thresholds, 'regressions' => $regressions,
        'totals' => $totals, 'layers_ns' => (object) $layers, 'files' => (object) $files,
        'signals' => signalChanges($base->signals, $head->signals),
    ];
}
