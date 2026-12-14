<?php

declare(strict_types=1);

namespace Dawdle;

use JsonException;
use RuntimeException;
use stdClass;

const ACTIVITY_COUNTERS = ['sql_ops', 'factory_sql_ops', 'sleeps', 'gc_calls', 'kernel_inits'];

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

/** Validate the report without imposing a closed list of layer or signal names. */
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
        || !is_string($doc->scope ?? null) || $doc->scope === ''
        || !is_array($doc->slowest ?? null) || !is_array($doc->excluded ?? null)
        || !is_int($doc->runner_exit ?? null) || !counter($doc->runner_ns ?? null)
        || (!is_int($doc->min_ms ?? null) && !is_float($doc->min_ms ?? null))
        || !is_finite($doc->min_ms) || $doc->min_ms < 0
        || !($doc->totals ?? null) instanceof stdClass || !($doc->files ?? null) instanceof stdClass
        || !($doc->signals ?? null) instanceof stdClass) {
        throw new RuntimeException("$error with runner metadata, totals, files and signals.");
    }
    // Reports from before partial reports were introduced are complete.
    $doc->incomplete_processes ??= 0;
    $doc->partial ??= false;
    if (!counter($doc->incomplete_processes) || $doc->partial !== ($doc->incomplete_processes > 0)) {
        throw new RuntimeException("$error with consistent partial and incomplete_processes.");
    }
    $t = $doc->totals;
    foreach (['tests', 'invalid_tests', 'clipped_tests', 'wall_ns', ...ACTIVITY_COUNTERS] as $key) {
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
    validateLayers($t, $error);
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

/** @return array<string, int|float|string> */
function runInfo(stdClass $doc): array
{
    return ['php' => $doc->php, 'runner_exit' => $doc->runner_exit, 'incomplete_processes' => $doc->incomplete_processes,
        'min_ms' => $doc->min_ms,
        'tests' => $doc->totals->tests, 'invalid_tests' => $doc->totals->invalid_tests,
        'clipped_tests' => $doc->totals->clipped_tests];
}

/** Reports can come from other checkouts. Don't replay terminal control codes. */
function reportLabel(string $value): string
{
    return (string) preg_replace('/\p{Cc}/u', '?', $value);
}
