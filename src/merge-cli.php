<?php

declare(strict_types=1);

namespace Dawdle;

use InvalidArgumentException;

/** @param list<string> $args */
function runMerge(array $args): int
{
    $format = 'human';
    $out = $buckets = null;
    $paths = [];
    while ($args) {
        $arg = array_shift($args);
        if ($arg === '--') {
            $paths = [...$paths, ...$args];
            break;
        }
        if (!str_starts_with($arg, '-')) {
            $paths[] = $arg;
            continue;
        }
        $parts = explode('=', $arg, 2);
        $key = $parts[0];
        if (!in_array($key, ['--format', '--out', '--rebalance'], true)) {
            throw new InvalidArgumentException('Unknown merge option. Try --help.');
        }
        $value = optionValue($key, $parts[1] ?? null, $args);
        if ($key === '--format') {
            $format = $value;
        } elseif ($key === '--out') {
            $out = $value;
        } elseif (preg_match('/^[1-9][0-9]*$/D', $value) && (int) $value >= 1 && (int) $value <= 1024) {
            $buckets = (int) $value;
        } else {
            throw new InvalidArgumentException('Use --rebalance with 1 to 1024 buckets.');
        }
    }
    if (count($paths) < 2) {
        throw new InvalidArgumentException('Usage: dawdle merge [options] shard1.json shard2.json [...]');
    }
    checkOutput($out);
    $doc = mergeReports($paths, $buckets ?? count($paths));
    $mask = umask(0077);
    try {
        emitReport($doc, $format, $out);
    } finally {
        umask($mask);
    }
    if ($format === 'human') {
        humanMerge($doc);
    }
    return 0;
}

/** @param array<string, mixed> $doc */
function humanMerge(array $doc): void
{
    $p = $doc['pipeline'];
    printf("Dawdle merge | %d shards | %d cases | %.3f s in cases | %.3f runner-s total\n",
        $p['units'], $doc['totals']['tests'], $doc['totals']['wall_ns'] / 1e9, $p['sum_runner_ns'] / 1e9);
    foreach ($doc['warnings'] as $warning) {
        echo "WARNING: $warning\n";
    }
    if ($doc['database_drivers']) {
        printf("Database drivers: %s\n", implode(', ', $doc['database_drivers']));
    }
    printf("Critical path (simultaneous start): %.3f s | straggler #%d %s\n",
        $p['critical_path_ns'] / 1e9, $p['straggler_unit'], reportLabel($p['straggler']));
    printf("Mean %.3f s | median %.3f s | imbalance (max / mean) %s\n", $p['mean_unit_ns'] / 1e9,
        $p['median_unit_ns'] / 1e9, $p['imbalance_ratio'] === null ? 'n/a' : sprintf('%.2fx', $p['imbalance_ratio']));
    $plan = $p['lpt'];
    printf("LPT estimate by file: %.3f s bottleneck across %d buckets (case time only, not a guarantee)\n",
        $plan['estimated_max_ns'] / 1e9, count($plan['buckets']));
    foreach ($plan['buckets'] as $i => $bucket) {
        printf("  #%d %.3f s | %d file(s) | largest: %s\n", $i + 1, $bucket['wall_ns'] / 1e9,
            count($bucket['files']), reportLabel($bucket['files'][0] ?? '-'));
    }
    echo "Check suite and database compatibility before moving files. Full assignments in JSON.\n";
    if (isset($doc['outside'])) {
        humanOutside($doc['outside'], $doc['totals']['wall_ns'], true);
    }
    humanFindings($doc);
}
