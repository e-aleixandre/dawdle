<?php

declare(strict_types=1);

// Recompute the published comparison from the retained samples and counters.
$proof = json_decode(file_get_contents(__DIR__ . '/parity.json'), true, flags: JSON_THROW_ON_ERROR);
$input = fopen(__DIR__ . '/results.csv', 'rb');
$columns = fgetcsv($input, escape: '');
$data = [];
$assertions = [];
while (($values = fgetcsv($input, escape: '')) !== false) {
    $row = array_combine($columns, $values);
    $name = $row['suite'];
    $id = $row['condition'];
    if (!isset($proof['series'][$name])) {
        throw new RuntimeException("Unknown workload: $name");
    }
    $metrics = $proof['series'][$name]['metrics'];
    if (!in_array($id, ['A', 'C'], true) || (int) $row['tests'] !== $metrics['tests']
        || (float) $row['wall_s'] <= 0 || $metrics['clipped_tests'] !== 0
        || ($id !== 'A' && ($row['tests'] !== $row['observed'] || (int) $row['sql_ops'] !== $metrics['sql_ops']))) {
        throw new RuntimeException("Invalid coverage or clock: $name / $id");
    }
    $data[$name][$id][] = (float) $row['wall_s'];
    $assertions[$name][$row['assertions']] = true;
}
fclose($input);
if (count($data) !== count($proof['series'])) {
    throw new RuntimeException('Missing workload');
}
foreach ($data as $name => $groups) {
    $n = count($groups['A'] ?? []);
    if (!$n || $n !== count($groups['C'] ?? []) || count($assertions[$name]) !== 1) {
        throw new RuntimeException("Unbalanced conditions or assertion drift: $name");
    }
    $means = array_map(static fn(array $times): float => array_sum($times) / count($times), $groups);
    printf("%-20s %2d per condition | plain %.4fs | Dawdle %.4fs | overhead %+.2f%%\n", $name, $n,
        $means['A'], $means['C'], 100 * ($means['C'] / $means['A'] - 1));
}
