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
    // Reports before 0.6.0 name no drivers: only compare two that do.
    if (isset($base->database_drivers, $head->database_drivers) && $base->database_drivers !== $head->database_drivers) {
        $names = static fn(array $drivers): string => $drivers ? implode(', ', $drivers) : 'none';
        $warnings[] = 'Database drivers differ: ' . $names($base->database_drivers) . ' -> ' . $names($head->database_drivers) . '.';
    }
    if ((float) $a['min_ms'] !== (float) $b['min_ms']) {
        $warnings[] = "min_ms: $a[min_ms] -> $b[min_ms] (different finding thresholds).";
    }
    return $warnings;
}

/** A finding's identity across reports: its kind and location, never its weight.
 * A report before 0.7.0 located framework hashing at each call site: those findings add up to one.
 * @return array<string, mixed>
 */
function findingIdentity(stdClass $finding): array
{
    return ['kind' => $finding->kind] + findingLocation($finding->kind, array_intersect_key((array) $finding, array_flip(LOCATION)))[0];
}

/**
 * Findings are suite totals, not truncated lists, so a finding missing on one
 * side was below that report's min_ms or not observed at all. Matches need a
 * change of at least 10 ms and 20% of the base to count.
 * @param list<stdClass> $base
 * @param list<stdClass> $head
 * @return list<array<string, mixed>>
 */
function findingChanges(array $base, array $head): array
{
    $pairs = [];
    foreach (['base' => $base, 'head' => $head] as $side => $findings) {
        foreach ($findings as $f) {
            // Layer totals already compare in layers_ns; a layer crossing the hotspot share is not a change.
            if (isset($f->top_files)) {
                continue;
            }
            $identity = findingIdentity($f);
            $key = json_encode($identity, JSON_THROW_ON_ERROR);
            $pairs[$key] ??= $identity;
            [$ns, $cases] = $pairs[$key][$side] ?? [0, null];
            $pairs[$key][$side] = [$ns + $f->exposed_ns, isset($f->cases) ? ($cases ?? 0) + $f->cases : $cases];
        }
    }
    $changes = [];
    foreach ($pairs as $pair) {
        [$before, $beforeCases] = $pair['base'] ?? [0, null];
        [$after, $afterCases] = $pair['head'] ?? [0, null];
        $time = change($before, $after);
        if (!isset($pair['base'])) {
            $status = 'new';
        } elseif (!isset($pair['head'])) {
            $status = 'resolved';
        } elseif (abs($time['delta']) < 10_000_000 || abs($time['delta']) * 5 < $time['base']) {
            continue;
        } else {
            $status = $time['delta'] > 0 ? 'increased' : 'decreased';
        }
        unset($pair['base'], $pair['head']);
        $cases = $beforeCases === null && $afterCases === null ? [] : ['cases' => change($beforeCases ?? 0, $afterCases ?? 0)];
        $changes[] = $pair + ['status' => $status, 'exposed_ns' => $time] + $cases;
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
    // A run without observed work outside cases carries no outside block.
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
        'schema' => 'dawdle-diff/2', 'base' => runInfo($base), 'head' => runInfo($head),
        'warnings' => comparisonWarnings($base, $head), 'thresholds' => $thresholds, 'regressions' => $regressions,
        'totals' => $totals, 'layers_ns' => (object) $layers,
        'findings' => findingChanges($base->findings, $head->findings), 'files' => (object) $files,
    ];
}
