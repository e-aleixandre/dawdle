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
 */
function evidenceCounters(mixed $rows, array $fields): stdClass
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
            $result[$key] = evidenceCounters($value, ['top_level', 'nested', 'calls', 'inclusive_ns']);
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
    return $result + ['examples' => array_map(shardEntry(...), $finding->examples)];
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
    $outside = [];
    if (isset($doc->outside)) {
        $wait = array_intersect_key((array) $doc->outside, ['max_wait_site' => 1, 'max_wait_packages' => 1]);
        $outside = ['outside' => shardMetrics((object) array_diff_key((array) $doc->outside, $wait), $limit) + $wait];
    }
    return ['totals' => shardMetrics($doc->totals, $limit), 'files' => $files, 'findings' => $findings,
        'excluded' => array_map(shardEntry(...), $doc->excluded), 'slowest' => array_map(shardEntry(...), $doc->slowest)] + $outside;
}
