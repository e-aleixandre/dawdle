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
    return $result;
}

/** Project nested evidence onto the counters exported by the native analyzer.
 * @param list<string> $fields
 * @param list<string> $optional Counters that reports from older versions do not have.
 */
function evidenceCounters(mixed $rows, array $fields, array $optional = []): stdClass
{
    if (!$rows instanceof stdClass) {
        throw new RuntimeException('Invalid shard: expected a map of counters.');
    }
    $result = new stdClass();
    foreach ((array) $rows as $name => $row) {
        $counters = [];
        foreach ($fields as $field) {
            if (!counter($row->$field ?? null)) {
                throw new RuntimeException('Invalid shard: missing or invalid evidence counter.');
            }
            $counters[$field] = $row->$field;
        }
        foreach ($optional as $field) {
            if (is_object($row) && property_exists($row, $field)) {
                if (!counter($row->$field)) {
                    throw new RuntimeException('Invalid shard: invalid evidence counter.');
                }
                $counters[$field] = $row->$field;
            }
        }
        $result->$name = $counters;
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
        if ($key === 'by_class') {
            $result[$key] = evidenceCounters($value, ['top_level', 'nested', 'calls', 'inclusive_ns'], ['nested_ns']);
        } elseif (is_int($value) || is_bool($value) || is_float($value)
            || (is_string($value) && in_array($key, ['file', 'method', 'reason', 'phase', 'retained_over'], true))) {
            $result[$key] = $value;
        }
    }
    return $result;
}

/** A finding's location and weight; its advice is written again for the merged report.
 * @return array<string, mixed>
 */
function shardFinding(stdClass $finding): array
{
    $result = array_intersect_key((array) $finding, array_flip(['kind', 'framework', ...LOCATION]));
    foreach (['exposed_ns', 'cases', 'files', ...FINDING_SUMS, ...FINDING_PEAKS, 'has_subprocesses'] as $key) {
        if (isset($finding->$key) && (is_int($finding->$key) || is_bool($finding->$key))) {
            $result[$key] = $finding->$key;
        }
    }
    // Password hashing by a framework and collections that a library asks for have no site of their own: each example names it.
    $sited = in_array($finding->kind, ['password_hashing', 'explicit_gc'], true) && !isset($finding->site);
    $example = static fn(stdClass $e): array => shardEntry($e) + ($sited && is_string($e->site ?? null) ? ['site' => $e->site] : []);
    return $result + ['examples' => array_map($example, $finding->examples)];
}

/** Work outside cases, balanced like case time, with the slowest wait's caller as text.
 * @return array<string, mixed>
 */
function shardOutside(mixed $outside, int $limit): array
{
    $error = 'Invalid shard outside block: expected';
    if (!$outside instanceof stdClass) {
        throw new RuntimeException("$error an object.");
    }
    validateLayers($outside, $error);
    $phases = [$outside->before_first_ns ?? null, $outside->between_ns ?? null, $outside->after_last_ns ?? null];
    if (array_filter($phases, counter(...)) !== $phases || array_sum($phases) !== $outside->wall_ns) {
        throw new RuntimeException("$error phases summing to wall_ns.");
    }
    if (!counter($outside->max_wait_ns ?? null)) {
        throw new RuntimeException("$error the slowest wait.");
    }
    $wait = array_intersect_key((array) $outside, ['max_wait_site' => 1, 'max_wait_packages' => 1]);
    $packages = $wait['max_wait_packages'] ?? null;
    $named = is_array($packages) && $packages && array_is_list($packages) && array_filter($packages, 'is_string') === $packages;
    if (!is_string($wait['max_wait_site'] ?? '') || ($packages !== null && !$named)) {
        throw new RuntimeException("$error a site and packages of the slowest wait.");
    }
    return shardMetrics((object) array_diff_key((array) $outside, $wait), $limit) + $wait;
}

/** @return array<string, mixed> */
function shardData(stdClass $doc, int $limit): array
{
    $files = [];
    foreach ($doc->files as $path => $file) {
        validateLayers($file, 'Invalid shard file: expected');
        $files[$path] = shardMetrics($file, $limit);
    }
    $findings = new Findings();
    // Layer hotspots are recomputed from the merged totals.
    $located = array_filter($doc->findings, static fn(stdClass $f): bool => !isset($f->top_files));
    $findings->import(array_values(array_map(shardFinding(...), $located)), 0);
    $outside = isset($doc->outside) ? ['outside' => shardOutside($doc->outside, $limit)] : [];
    // Reports before 0.6.0 name no drivers, and a serial report ran in one process.
    return ['totals' => shardMetrics($doc->totals, $limit), 'files' => $files, 'findings' => $findings,
        'excluded' => array_map(shardEntry(...), $doc->excluded), 'slowest' => array_map(shardEntry(...), $doc->slowest),
        'database_drivers' => $doc->database_drivers ?? [], 'processes' => $doc->workers ?? 1] + $outside;
}
