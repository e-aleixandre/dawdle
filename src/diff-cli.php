<?php

declare(strict_types=1);

namespace Dawdle;

use InvalidArgumentException;

/** @param list<string> $args */
function runDiff(array $args): int
{
    $format = 'human';
    $out = null;
    $fail = false;
    $thresholds = DIFF_THRESHOLDS;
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
        if ($arg === '--fail-on-regression') {
            $fail = true;
            continue;
        }
        $parts = explode('=', $arg, 2);
        $key = $parts[0];
        $name = str_replace('-', '_', substr($key, 2));
        if ($key === '--format') {
            $format = optionValue($key, $parts[1] ?? null, $args);
        } elseif ($key === '--out') {
            $out = optionValue($key, $parts[1] ?? null, $args);
        } elseif (str_starts_with($key, '--') && !str_contains($key, '_') && isset($thresholds[$name])) {
            $value = optionValue($key, $parts[1] ?? null, $args);
            if (!is_numeric($value) || (float) $value < 0 || !is_finite((float) $value * 1e6)) {
                throw new InvalidArgumentException("$key requires a finite non-negative number.");
            }
            $thresholds[$name] = (float) $value;
        } else {
            throw new InvalidArgumentException("Unknown diff option $key. Try --help.");
        }
    }
    if (count($paths) !== 2) {
        throw new InvalidArgumentException('Usage: dawdle diff [options] base.json head.json');
    }
    checkOutput($out);
    $diff = compareReports(readReport($paths[0], 'base'), readReport($paths[1], 'head'), $thresholds);
    if ($out !== null || $format === 'json') {
        emitJson($diff, $format, $out);
    }
    if ($format === 'human') {
        humanDiff($diff);
    }
    return $fail && $diff['regressions'] ? 1 : 0;
}

function diffValue(int $n, bool $time, bool $signed = false): string
{
    $sign = $signed && $n > 0 ? '+' : '';
    return $sign . ($time ? sprintf('%.3f ms', $n / 1e6) : $n);
}

/** @param array<string, int|float|null> $change */
function diffDelta(array $change, bool $time): string
{
    if ($change['delta'] === 0) {
        return $time ? '0 ms' : '0';
    }
    $pct = $change['pct'];
    return diffValue((int) $change['delta'], $time, true) . ($pct === null ? ' (n/a)' : sprintf(' (%+.1f%%)', $pct));
}

/** Where code probably went when its lines changed: both lines, or how many when nothing tells which is which.
 * @param array{base: array<string, int>, head: array<string, int>} $sites
 */
function movedSites(array $sites): string
{
    ['base' => $base, 'head' => $head] = $sites;
    $was = (string) array_key_first($base);
    $is = (string) array_key_first($head);
    if (count($base) === 1 && count($head) === 1) {
        return "$is (probably was line " . substr($was, strlen(siteFile($was)) + 1) . ')';
    }
    return sprintf('%s (%s -> %d, unclear which is which)', siteFile($is), quantity(count($base), 'site'), count($head));
}

/** @param array<string, mixed> $diff */
function humanDiff(array $diff): void
{
    $a = $diff['base'];
    $b = $diff['head'];
    printf("Dawdle diff | base -> head | %d -> %d cases\n", $a['tests'], $b['tests']);
    foreach ($diff['warnings'] as $warning) {
        echo 'WARNING: ', reportLabel($warning), "\n";
    }
    foreach (['wall_ns' => 'Cases', 'cpu_ns' => 'PHP CPU', 'child_cpu_ns' => 'Child CPU', 'runner_ns' => 'Runner',
        'sql_ops' => 'SQL ops', 'factory_sql_ops' => 'Factory SQL', 'sleeps' => 'Sleeps', 'gc_calls' => 'GC calls', 'kernel_inits' => 'Kernel inits', 'outside_ns' => 'Outside'] as $key => $label) {
        $c = $diff['totals'][$key] ?? null;
        // Most suites start no child process.
        if ($c === null || ($key === 'child_cpu_ns' && !$c['base'] && !$c['head'])) {
            continue;
        }
        $time = str_ends_with($key, '_ns');
        printf("  %-12s %13s -> %13s  %s\n", $label, diffValue($c['base'], $time), diffValue($c['head'], $time), diffDelta($c, $time));
    }
    if (isset($diff['cpu_note'])) {
        echo $diff['cpu_note'], "\n";
    }
    if ($diff['regressions']) {
        $blind = isset($diff['cpu_note']) && in_array('wall_ns', $diff['regressions'], true) ? ' (they do not look at CPU)' : '';
        echo 'Regression thresholds exceeded: ', implode(', ', $diff['regressions']), "$blind\n";
    }
    $layers = array_filter((array) $diff['layers_ns'], static fn(array $c): bool => $c['delta'] !== 0);
    uasort($layers, static fn(array $a, array $b): int => abs($b['delta']) <=> abs($a['delta']));
    if ($layers) {
        echo "Largest exclusive layer changes:\n";
        foreach (array_slice($layers, 0, 5, true) as $name => $c) {
            printf("  %-16s %s\n", reportLabel((string) $name), diffDelta($c, true));
        }
    }
    $files = (array) $diff['files'];
    foreach (['wall_ns' => 'case time', 'sql_ops' => 'SQL ops'] as $metric => $label) {
        uasort($files, static fn(array $a, array $b): int => $b[$metric]['delta'] <=> $a[$metric]['delta']);
        foreach ([1 => 'increases', -1 => 'decreases'] as $sign => $direction) {
            $top = $sign === 1 ? array_slice($files, 0, 3, true) : array_reverse(array_slice($files, -3, 3, true), true);
            $title = "Largest $label $direction by file:\n";
            foreach ($top as $path => $file) {
                if ($sign * $file[$metric]['delta'] <= 0) {
                    break;
                }
                echo $title;
                $title = '';
                $status = $file['status'] === 'matched' ? '' : ' [' . $file['status'] . ']';
                $cpu = $metric === 'wall_ns' && isset($file['cpu_ns']) ? '  CPU (PHP + children) ' . diffDelta(usedCpu($file), true) : '';
                printf("  %-24s %s%s%s\n", diffDelta($file[$metric], $metric === 'wall_ns'), reportLabel((string) $path), $status, $cpu);
            }
        }
    }
    if ($diff['findings']) {
        echo "Finding changes (suite totals, not savings):\n";
        foreach (array_slice($diff['findings'], 0, 5) as $f) {
            $kind = $f['kind'] . (isset($f['layer']) ? " {$f['layer']}" : '') . (isset($f['pattern']) ? " ({$f['pattern']})" : '')
                . (isset($f['scope']) ? " ({$f['scope']})" : '');
            $where = isset($f['sites']) ? movedSites($f['sites']) : $f['site'] ?? $f['file'] ?? $f['factory'] ?? $f['packages'][0] ?? '';
            $cases = isset($f['cases']) ? sprintf(', cases %d -> %d', $f['cases']['base'], $f['cases']['head']) : '';
            $least = $f['least_change_ns'] ?? 0;
            $hidden = $least > abs($f['exposed_ns']['delta']) ? sprintf(', at least %s changed', diffValue($least, true)) : '';
            printf("  %s %s  %s%s%s  %s\n", str_replace('_', ' ', $f['status']), reportLabel($kind), diffDelta($f['exposed_ns'], true), $hidden, $cases,
                reportLabel($where));
        }
        if (count($diff['findings']) > 5) {
            $moved = count(array_filter(array_slice($diff['findings'], 5), static fn(array $f): bool => $f['status'] === 'probably_moved'));
            printf("  +%d more in JSON%s.\n", count($diff['findings']) - 5, $moved ? ", $moved of them probably moved" : '');
        }
    }
    echo "Verify timing changes with repeated runs of the same tests without the profiler.\n";
}
