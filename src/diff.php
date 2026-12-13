<?php

declare(strict_types=1);

namespace Dawdle;

use JsonException;
use RuntimeException;
use stdClass;

const DIFF_COUNTERS = ['sql_ops', 'factory_sql_ops', 'sleeps', 'gc_calls', 'kernel_inits'];
const DIFF_THRESHOLDS = [
    'max_wall_pct' => 15, 'min_wall_delta_ms' => 100,
    'max_sql_pct' => 10, 'min_sql_delta' => 20,
];

function counter(mixed $value): bool
{
    return is_int($value) && $value >= 0;
}

/** Excluded cases advance the index but never contribute metrics or signals. */
function validateCaseLists(stdClass $doc, string $error): void
{
    $observed = $doc->totals->tests + $doc->totals->invalid_tests;
    $excluded = [];
    $lists = ['excluded' => $doc->excluded, 'slowest' => $doc->slowest];
    foreach ((array) $doc->signals as $kind => $entries) {
        $lists["signals.$kind"] = $entries;
    }
    foreach ($lists as $list => $entries) {
        if (!is_array($entries) || count($entries) > MAX_PER_SIGNAL) {
            throw new RuntimeException("$error bounded case lists.");
        }
        $seen = [];
        foreach ($entries as $entry) {
            $index = $entry->case_index ?? null;
            if (!is_string($entry->file ?? null) || !is_string($entry->method ?? null)
                || !is_int($index) || $index < 1 || $index > $observed || isset($seen[$index]) || isset($excluded[$index])) {
                throw new RuntimeException("$error valid case identities.");
            }
            $seen[$index] = true;
            if ($list === 'excluded') {
                if (!is_string($entry->reason ?? null) || count($seen) > $doc->totals->invalid_tests) {
                    throw new RuntimeException("$error excluded cases.");
                }
                $excluded[$index] = true;
                continue;
            }
            $metric = $list === 'slowest' ? 'wall_ns' : 'exposed_ns';
            if (!isset($doc->files->{$entry->file}) || count($seen) > $doc->totals->tests
                || !counter($entry->$metric ?? null) || ($metric === 'exposed_ns' && !$entry->$metric)) {
                throw new RuntimeException("$error valid case files and timings.");
            }
        }
    }
}

/** Validate the report without imposing a closed list of layer or signal names. */
function readDiffReport(string $path, string $side): stdClass
{
    if (str_contains($path, '://') || !is_file($path) || ($json = @file_get_contents($path)) === false) {
        throw new RuntimeException("Expected a readable local file for $side.");
    }
    try {
        $doc = json_decode($json, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException("Invalid JSON in $side: " . $e->getMessage());
    }
    $error = "Invalid $side report: expected " . SCHEMA;
    if (($doc->schema ?? null) !== SCHEMA || !is_string($doc->php ?? null) || $doc->php === ''
        || !is_string($doc->scope ?? null) || $doc->scope === ''
        || !is_array($doc->slowest ?? null) || !is_array($doc->excluded ?? null)
        || !is_int($doc->runner_exit ?? null) || !counter($doc->runner_ns ?? null)
        || (!is_int($doc->min_ms ?? null) && !is_float($doc->min_ms ?? null))
        || !is_finite($doc->min_ms) || $doc->min_ms < 0
        || !($doc->totals ?? null) instanceof stdClass || !($doc->files ?? null) instanceof stdClass
        || !($doc->signals ?? null) instanceof stdClass) {
        throw new RuntimeException("$error with runner metadata, totals, files and signals.");
    }
    $t = $doc->totals;
    foreach (['tests', 'invalid_tests', 'clipped_tests', 'wall_ns', ...DIFF_COUNTERS] as $key) {
        // With every case excluded, the producer omits the activity counters.
        if (in_array($key, DIFF_COUNTERS, true) && $t->tests === 0 && !property_exists($t, $key)) {
            $t->$key = 0;
        }
        if (!counter($t->$key ?? null)) {
            throw new RuntimeException("$error totals.$key.");
        }
    }
    if ((!$t->tests && !$t->invalid_tests) || $t->clipped_tests > $t->tests) {
        throw new RuntimeException("$error consistent case counts.");
    }
    if (!($t->layers_ns ?? null) instanceof stdClass) {
        throw new RuntimeException("$error totals.layers_ns object.");
    }
    foreach ((array) $t->layers_ns as $ns) {
        if (!counter($ns)) {
            throw new RuntimeException("$error layer times.");
        }
    }
    if (array_sum((array) $t->layers_ns) !== $t->wall_ns) {
        throw new RuntimeException("$error exclusive layers summing to wall_ns.");
    }
    foreach (['tests', 'wall_ns', 'sql_ops'] as $key) {
        $sum = 0;
        foreach ((array) $doc->files as $file) {
            if (!counter($file->$key ?? null) || ($key === 'tests' && !$file->tests)) {
                throw new RuntimeException("$error file $key.");
            }
            $sum += $file->$key;
        }
        if ($sum !== $t->$key) {
            throw new RuntimeException("$error file $key summing to totals.$key.");
        }
    }
    validateCaseLists($doc, $error);
    return $doc;
}

/** @return array{base:int, head:int, delta:int, pct:?float} */
function change(int $base, int $head): array
{
    $delta = $head - $base;
    return ['base' => $base, 'head' => $head, 'delta' => $delta, 'pct' => $base ? 100 * $delta / $base : null];
}

/** @return array<string, int|float|string> */
function runInfo(stdClass $doc): array
{
    return ['php' => $doc->php, 'runner_exit' => $doc->runner_exit, 'min_ms' => $doc->min_ms,
        'tests' => $doc->totals->tests, 'invalid_tests' => $doc->totals->invalid_tests,
        'clipped_tests' => $doc->totals->clipped_tests];
}

/** @return list<string> */
function comparisonWarnings(stdClass $base, stdClass $head): array
{
    $a = runInfo($base);
    $b = runInfo($head);
    $warnings = [];
    foreach (['runner_exit' => 'runner did not succeed', 'invalid_tests' => 'cases excluded',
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
    foreach (['wall_ns', ...DIFF_COUNTERS] as $key) {
        $totals[$key] = change($base->totals->$key, $head->totals->$key);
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
