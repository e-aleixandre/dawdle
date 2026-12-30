<?php

declare(strict_types=1);

namespace Dawdle;

use JsonException;
use RuntimeException;
use stdClass;

const ACTIVITY_COUNTERS = ['sql_ops', 'factory_sql_ops', 'sleeps', 'gc_calls', 'kernel_inits'];

/** Location fields that hold a list of names; the others hold one string. */
const LIST_LOCATIONS = ['packages', 'collectors'];

/** Fields the advice and the summaries read, by finding kind. */
const FINDING_FIELDS = ['hotspot' => ['layer'], 'sleep' => ['pattern'], 'repeated_reads' => ['scope', 'peak_select_count'],
    'password_hashing' => ['scope'], 'factory_cascade' => ['factory'], 'factory_loop' => ['file', 'max_builds'], 'destructive_db_reset' => ['scope'],
    'shared_lifecycle' => ['scope', 'site'], 'dataset_churn' => ['site', 'wall_ns'], 'explicit_gc' => ['calls']];

function counter(mixed $value): bool
{
    return is_int($value) && $value >= 0;
}

/** Excluded cases advance the index but never contribute metrics or findings. */
function validateCaseLists(stdClass $doc, string $error): void
{
    $observed = $doc->totals->tests + $doc->totals->invalid_tests;
    $excluded = [];
    $lists = ['excluded' => [$doc->excluded, MAX_LISTED], 'slowest' => [$doc->slowest, MAX_LISTED]];
    foreach ($doc->findings as $i => $finding) {
        $lists["findings.$i"] = [$finding->examples ?? [], FINDING_EXAMPLES];
    }
    foreach ($lists as $list => [$entries, $limit]) {
        if (!is_array($entries) || count($entries) > $limit) {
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
            if (!isset($doc->files->{$entry->file}) || count($seen) > $doc->totals->tests || !counter($entry->$metric ?? null)) {
                throw new RuntimeException("$error valid case files and timings.");
            }
            foreach ($list === 'slowest' ? CPU_METRICS : [] as $key) {
                if (property_exists($entry, $key) && !counter($entry->$key)) {
                    throw new RuntimeException("$error valid case CPU times.");
                }
            }
        }
    }
}

/** Findings name what they locate with strings or lists of strings, and weigh it with counters. */
function validateFindings(stdClass $doc, string $error): void
{
    if (!array_is_list($doc->findings)) {
        throw new RuntimeException("$error a findings list.");
    }
    foreach ($doc->findings as $f) {
        if (!$f instanceof stdClass || !is_string($f->kind ?? null) || !is_string($f->framework ?? null)
            || !counter($f->exposed_ns ?? null) || !$f->exposed_ns || !counter($f->files ?? null)
            || (isset($f->top_files) ? !is_array($f->top_files) : !counter($f->cases ?? null) || !($f->examples ?? null))
            || array_diff(FINDING_FIELDS[$f->kind] ?? [], array_keys((array) $f))
            || (isset($f->peak_select_count) && !counter($f->peak_select_count))
            || ($f->kind === 'explicit_gc' && (!counter($f->calls) || !$f->calls))
            || ($f->kind === 'factory_loop' && !counter($f->max_builds ?? null))
            || (isset($f->polling_cases) && !counter($f->polling_cases))
            // Work factors PHP accepts: bcrypt's cost from 4 to 31, Argon2's time_cost from 1.
            || (isset($f->max_cost) && (!is_int($f->max_cost) || $f->max_cost < 4 || $f->max_cost > 31))
            || (isset($f->max_time_cost) && (!counter($f->max_time_cost) || !$f->max_time_cost))) {
            throw new RuntimeException("$error findings with kind, weight and examples.");
        }
        foreach (array_intersect_key((array) $f, array_flip(LOCATION)) as $key => $value) {
            $valid = in_array($key, LIST_LOCATIONS, true)
                ? is_array($value) && $value && array_is_list($value) && array_filter($value, 'is_string') === $value
                : is_string($value);
            if (!$valid) {
                throw new RuntimeException("$error finding locations.");
            }
        }
        foreach ($f->top_files ?? [] as $top) {
            if (!is_string($top->file ?? null) || !isset($doc->files->{$top->file}) || !counter($top->layer_ns ?? null)
                || !counter($top->tests ?? null)) {
                throw new RuntimeException("$error hotspot files.");
            }
        }
    }
}

function validateLayers(stdClass $metrics, string $error): void
{
    if (!($metrics->layers_ns ?? null) instanceof stdClass) {
        throw new RuntimeException("$error a layers_ns object.");
    }
    foreach ((array) $metrics->layers_ns as $ns) {
        if (!counter($ns)) {
            throw new RuntimeException("$error layer times.");
        }
    }
    if (array_sum((array) $metrics->layers_ns) !== $metrics->wall_ns) {
        throw new RuntimeException("$error exclusive layers summing to wall_ns.");
    }
}

/** Validate the report without imposing a closed list of layer or finding kinds. */
function readReport(string $path, string $side): stdClass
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
        || !is_string($doc->dawdle_version ?? '') || !is_string($doc->scope ?? null) || $doc->scope === ''
        || !is_array($doc->slowest ?? null) || !is_array($doc->excluded ?? null)
        || !is_int($doc->runner_exit ?? null) || !counter($doc->runner_ns ?? null)
        || (!is_int($doc->min_ms ?? null) && !is_float($doc->min_ms ?? null))
        || !is_finite($doc->min_ms) || $doc->min_ms < 0
        || !($doc->totals ?? null) instanceof stdClass || !($doc->files ?? null) instanceof stdClass
        || !is_array($doc->findings ?? null) || !is_array($doc->frameworks ?? null)) {
        throw new RuntimeException("$error with runner metadata, totals, files and findings.");
    }
    if (!counter($doc->incomplete_processes ?? null) || ($doc->partial ?? null) !== ($doc->incomplete_processes > 0)) {
        throw new RuntimeException("$error with consistent partial and incomplete_processes.");
    }
    // Reports before 0.6.0 name no drivers.
    $drivers = property_exists($doc, 'database_drivers') ? $doc->database_drivers : [];
    if (!is_array($drivers) || !array_is_list($drivers)
        || array_filter($drivers, static fn(mixed $d): bool => !is_string($d) || !preg_match(DRIVER_NAME, $d))) {
        throw new RuntimeException("$error with database_drivers as a list of driver names.");
    }
    if (isset($doc->workers) && (!counter($doc->workers) || !$doc->workers)) {
        throw new RuntimeException("$error with a positive workers count.");
    }
    $t = $doc->totals;
    // Reports up to 0.9.0 measure no CPU: absent is not zero.
    $cpu = array_values(array_filter(CPU_METRICS, static fn(string $key): bool => property_exists($t, $key)));
    if ($cpu && $cpu !== CPU_METRICS) {
        throw new RuntimeException("$error totals with cpu_ns and child_cpu_ns, or neither.");
    }
    foreach (['tests', 'invalid_tests', 'clipped_tests', 'wall_ns', ...$cpu, ...ACTIVITY_COUNTERS] as $key) {
        // With every case excluded, the producer omits the activity counters.
        if (in_array($key, ACTIVITY_COUNTERS, true) && $t->tests === 0 && !property_exists($t, $key)) {
            $t->$key = 0;
        }
        if (!counter($t->$key ?? null)) {
            throw new RuntimeException("$error totals.$key.");
        }
    }
    if ((!$t->tests && !$t->invalid_tests) || $t->clipped_tests > $t->tests) {
        throw new RuntimeException("$error consistent case counts.");
    }
    if (isset($t->symfony_profiler_cases) && (!counter($t->symfony_profiler_cases) || $t->symfony_profiler_cases > $t->tests)) {
        throw new RuntimeException("$error totals.symfony_profiler_cases.");
    }
    // Present only when some case clipped: the cases each bounded table clipped.
    if (isset($t->clipped_limits) && (!$t->clipped_limits instanceof stdClass
        || array_filter((array) $t->clipped_limits, static fn(mixed $n): bool => !counter($n) || $n > $t->clipped_tests))) {
        throw new RuntimeException("$error totals.clipped_limits.");
    }
    // Present only when some case was excluded: those cases by reason.
    if (isset($t->excluded_by_reason) && (!$t->excluded_by_reason instanceof stdClass
        || array_filter((array) $t->excluded_by_reason, static fn(mixed $n): bool => !counter($n) || !$n)
        || array_sum((array) $t->excluded_by_reason) !== $t->invalid_tests)) {
        throw new RuntimeException("$error totals.excluded_by_reason.");
    }
    validateLayers($t, $error);
    foreach (['tests', 'wall_ns', 'sql_ops', ...$cpu] as $key) {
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
    validateFindings($doc, $error);
    validateCaseLists($doc, $error);
    return $doc;
}

/** Versions measure and classify time in their own way.
 * @param list<mixed> $versions
 */
function versionsDiffer(array $versions): bool
{
    return count(array_unique($versions)) > 1 || in_array('mixed', $versions, true);
}

/** @return array<string, int|float|string> */
function runInfo(stdClass $doc): array
{
    // Reports up to 0.9.0 do not say which version made them.
    return ['dawdle_version' => $doc->dawdle_version ?? 'unknown', 'php' => $doc->php, 'runner_exit' => $doc->runner_exit, 'incomplete_processes' => $doc->incomplete_processes,
        'min_ms' => $doc->min_ms,
        'tests' => $doc->totals->tests, 'invalid_tests' => $doc->totals->invalid_tests,
        'clipped_tests' => $doc->totals->clipped_tests];
}
