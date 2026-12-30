<?php

declare(strict_types=1);

namespace Dawdle;

use stdClass;

const DIFF_THRESHOLDS = [
    'max_wall_pct' => 15, 'min_wall_delta_ms' => 100,
    'max_sql_pct' => 10, 'min_sql_delta' => 20,
];

/** Runs of the same code on a shared machine differ by up to this much CPU: see docs/diff.md. */
const CPU_NOTE_MIN_PCT = 15;
const CPU_NOTE_MIN_NS = 100_000_000;

/** @return array{base:int, head:int, delta:int, pct:?float} */
function change(int $base, int $head): array
{
    $delta = $head - $base;
    return ['base' => $base, 'head' => $head, 'delta' => $delta, 'pct' => $base ? 100 * $delta / $base : null];
}

/** Which way a time went, or 0 for a change that repeated runs of the same code also show.
 * @param array{base:int, head:int, delta:int, pct:?float} $time
 */
function timeDirection(array $time): int
{
    return abs($time['delta']) >= CPU_NOTE_MIN_NS && 100 * abs($time['delta']) >= CPU_NOTE_MIN_PCT * $time['base'] ? $time['delta'] <=> 0 : 0;
}

/**
 * How to read a case time that does not follow the CPU used, or null when they agree. The difference between
 * them is time not spent computing. A loaded machine changes it, and so does a real wait: only a new run tells.
 * @param array{base:int, head:int, delta:int, pct:?float} $wall
 * @param array{base:int, head:int, delta:int, pct:?float} $cpu
 */
function cpuNote(array $wall, array $cpu): ?string
{
    $work = timeDirection($cpu);
    $waiting = $wall['delta'] - $cpu['delta'];
    if ((!$work && !timeDirection($wall)) || 2 * abs($waiting) <= max(abs($wall['delta']), abs($cpu['delta']))) {
        return null;
    }
    $size = static fn(array $time, string $more, string $less, string $same): string => match (true) {
        abs($time['pct'] ?? 100) < .05 => $same,
        default => sprintf('%.1f%% %s', abs($time['pct'] ?? 100), $time['delta'] > 0 ? $more : $less),
    };
    return sprintf('Tests took %s and used %s CPU: %s, and they waited %s.', $size($wall, 'longer', 'less time', 'the same time'),
        $size($cpu, 'more', 'less', 'the same'),
        ['the code does less work', 'about the same work', 'the code does more work'][$work + 1], $waiting > 0 ? 'more' : 'less')
        . ($waiting > 0 ? ' A busier machine does that, and so does a slower database, network or lock.' : ' A less busy machine does that too.')
        . ' Repeat both runs on an equally idle machine ' . match (true) {
            // The work moved the time in the same direction: only its size is in doubt.
            ($waiting <=> 0) === $work => 'to know how much of the time is real.',
            $waiting > 0 => 'before you call it a regression.',
            default => 'before you call it an improvement.',
        };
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
    if (versionsDiffer([$a['dawdle_version'], $b['dawdle_version']])) {
        $warnings[] = "Dawdle version differs: $a[dawdle_version] -> $b[dawdle_version]. The same time can be in another layer or finding: "
            . 'measure both sides with one version.';
    }
    // Reports up to 0.9.0 measure no CPU: absent is not zero.
    if (isset($base->totals->cpu_ns) !== isset($head->totals->cpu_ns) && $a['tests'] && $b['tests']) {
        $warnings[] = 'CPU time is only in the ' . (isset($base->totals->cpu_ns) ? 'base' : 'head') . ' report, so it is not compared.';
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
 * side was below that report's min_ms or not observed at all.
 *
 * Editing a file moves its lines, so findings that differ only in the line of
 * their site are compared together. While one report has every line of the
 * other, each line is compared with itself. Otherwise nothing tells which line
 * became which: they are one change, with the sites of both reports, that
 * weighs the least that must have changed however they pair.
 * @param list<stdClass> $base
 * @param list<stdClass> $head
 * @return list<array<string, mixed>>
 */
function findingChanges(array $base, array $head): array
{
    $groups = [];
    foreach (['base' => $base, 'head' => $head] as $side => $findings) {
        foreach ($findings as $f) {
            // Layer totals already compare in layers_ns; a layer crossing the hotspot share is not a change.
            if (isset($f->top_files)) {
                continue;
            }
            $identity = findingIdentity($f);
            $site = $identity['site'] ?? '';
            $key = json_encode(['site' => siteFile($site)] + $identity, JSON_THROW_ON_ERROR);
            $groups[$key] ??= ['identity' => $identity, 'base' => [], 'head' => []];
            $groups[$key][$side][$site][] = $f;
        }
    }
    $changes = [];
    foreach ($groups as ['identity' => $identity, 'base' => $before, 'head' => $after]) {
        if (!array_diff_key($before, $after) || !array_diff_key($after, $before)) {
            foreach ($before + $after as $site => $_) {
                $where = $site !== '' ? ['site' => $site] : [];
                $changes[] = findingChange(array_replace($identity, $where), $before[$site] ?? [], $after[$site] ?? []);
            }
            continue;
        }
        $exposed = static fn(array $findings): int => array_sum(array_column($findings, 'exposed_ns'));
        $sites = ['base' => array_map($exposed, $before), 'head' => array_map($exposed, $after)];
        $where = array_diff_key($identity, ['site' => true]);
        // One site on each side can be named; several only by their list.
        $single = count($before) === 1 && count($after) === 1;
        $pairs = leastChanges(array_values($sites['base']), array_values($sites['head']));
        if (!array_filter($pairs, material(...))) {
            $status = 'probably_moved';
        } else {
            $status = $single ? null : 'unclear';
        }
        $changes[] = findingChange($where + ($single ? ['site' => array_key_first($after)] : []) + ['sites' => $sites],
            array_merge(...array_values($before)), array_merge(...array_values($after)), $status)
            + ($status === 'unclear' ? ['least_change_ns' => array_sum(array_map(abs(...), array_column($pairs, 'delta')))] : []);
    }
    $changes = array_values(array_filter($changes));
    $rank = static fn(array $c): array => [$c['status'] !== 'probably_moved', $c['least_change_ns'] ?? abs($c['exposed_ns']['delta'])];
    usort($changes, static fn(array $a, array $b): int => $rank($b) <=> $rank($a));
    return $changes;
}

/**
 * The smallest set of changes that turns one side's costs into the other's:
 * the largest with the largest, and a site without a pair whole. It is a lower
 * bound of what changed, not a guess of which site is which.
 * @param list<int> $base
 * @param list<int> $head
 * @return list<array{base: int, head: int, delta: int, pct: float|int|null}>
 */
function leastChanges(array $base, array $head): array
{
    rsort($base);
    rsort($head);
    return array_map(static fn(?int $a, ?int $b): array => change($a ?? 0, $b ?? 0), $base, $head);
}

/** @param array{base: int, head: int, delta: int, pct: float|int|null} $time */
function material(array $time): bool
{
    return abs($time['delta']) >= 10_000_000 && abs($time['delta']) * 5 >= $time['base'];
}

/** A site without its line; a data set's file::method has none. */
function siteFile(string $site): string
{
    return (string) preg_replace('/:\d+$/D', '', $site);
}

/**
 * A match needs a change of at least 10 ms and 20% of the base to count.
 * @param array<string, mixed> $where
 * @param list<stdClass> $base
 * @param list<stdClass> $head
 * @param ?string $status Decided by the caller when lines do not match.
 * @return array<string, mixed>|null
 */
function findingChange(array $where, array $base, array $head, ?string $status = null): ?array
{
    $sum = static fn(array $findings, string $key): int => array_sum(array_column($findings, $key));
    $time = change($sum($base, 'exposed_ns'), $sum($head, 'exposed_ns'));
    $status ??= match (true) {
        !$base => 'new',
        !$head => 'resolved',
        material($time) => $time['delta'] > 0 ? 'increased' : 'decreased',
        default => null,
    };
    if ($status === null) {
        return null;
    }
    // One case can be in several findings, so their counts do not add up to a number of cases.
    $cases = max(count($base), count($head)) === 1 ? ['cases' => change($sum($base, 'cases'), $sum($head, 'cases'))] : [];
    return $where + ['status' => $status, 'exposed_ns' => $time] + $cases;
}

/** CPU of PHP and its child processes together.
 * @param array<string, mixed> $metrics Compared metrics of the suite or of one file.
 * @return array{base:int, head:int, delta:int, pct:?float}
 */
function usedCpu(array $metrics): array
{
    ['cpu_ns' => $php, 'child_cpu_ns' => $children] = $metrics;
    return change($php['base'] + $children['base'], $php['head'] + $children['head']);
}

/**
 * @param array<string, int|float> $thresholds
 * @return array<string, mixed>
 */
function compareReports(stdClass $base, stdClass $head, array $thresholds): array
{
    $totals = ['runner_ns' => change($base->runner_ns, $head->runner_ns)];
    $measured = isset($base->totals->cpu_ns, $head->totals->cpu_ns);
    foreach (['wall_ns', ...ACTIVITY_COUNTERS] as $key) {
        $totals[$key] = change($base->totals->$key, $head->totals->$key);
    }
    foreach ($measured ? CPU_METRICS : [] as $key) {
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
        foreach ($measured ? CPU_METRICS : [] as $key) {
            $files[$path][$key] = change($before->$key ?? 0, $after->$key ?? 0);
        }
    }
    $note = $measured ? cpuNote($totals['wall_ns'], usedCpu($totals)) : null;
    return [
        'schema' => 'dawdle-diff/2', 'base' => runInfo($base), 'head' => runInfo($head),
        'warnings' => comparisonWarnings($base, $head), 'thresholds' => $thresholds, 'regressions' => $regressions,
        'totals' => $totals] + ($note !== null ? ['cpu_note' => $note] : []) + ['layers_ns' => (object) $layers,
        'findings' => findingChanges($base->findings, $head->findings), 'files' => (object) $files,
    ];
}
