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
        } elseif ($key === 'events') {
            $result[$key] = evidenceCounters($value, ['calls', 'inclusive_ns']);
        } elseif ($key === 'collectors') {
            if (!is_array($value) || array_filter($value, static fn($v): bool => !in_array($v, LAYERS['profiler'], true))) {
                throw new RuntimeException('Invalid shard: unknown profiler collector.');
            }
            $result[$key] = $value;
        } elseif (is_int($value) || is_bool($value) || is_float($value)
            || (is_string($value) && in_array($key, ['file', 'method', 'reason', 'scope', 'phase', 'pattern',
                'first_site', 'first_nonfactory_hash_site', 'recommendation'], true))) {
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
        validateLayers($file, 'Invalid shard file: expected');
        $files[$path] = shardMetrics($file, $limit);
    }
    foreach ($doc->signals as $kind => $entries) {
        $signals[$kind] = array_map(shardEntry(...), $entries);
    }
    return ['totals' => shardMetrics($doc->totals, $limit), 'files' => $files, 'signals' => $signals,
        'excluded' => array_map(shardEntry(...), $doc->excluded), 'slowest' => array_map(shardEntry(...), $doc->slowest)];
}
