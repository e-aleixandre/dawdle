<?php
declare(strict_types=1);

require __DIR__ . '/offline.php';

/** Each file stands for one case. Times below are in seconds. */
function shard(int $runner, array $durations): array
{
    $files = $slowest = $sleep = [];
    foreach ($durations as $path => $seconds) {
        $ns = $seconds * 1_000_000_000;
        $files[$path] = fileMetrics($ns, 1, 1) + ['layers_ns' => ['sleep' => $ns], 'max_sleep_ns' => $ns];
        $case = ['file' => $path, 'method' => 'testOne', 'case_index' => count($files)];
        $slowest[] = $case + ['wall_ns' => $ns];
        $sleep[] = $case + ['exposed_ns' => $ns, 'pattern' => 'fixed'];
    }
    $wall = array_sum($durations) * 1_000_000_000;
    $n = count($files);
    return report(['tests' => $n, 'sql_ops' => $n, 'wall_ns' => $wall, 'layers_ns' => ['sleep' => $wall],
        'sleeps' => $n, 'max_sleep_ns' => max($durations) * 1_000_000_000,
        'events' => ['Sleep' => ['calls' => $n, 'inclusive_ns' => $wall]]],
        ['runner_ns' => $runner * 1_000_000_000, 'slowest' => $slowest], $files, ['sleep' => $sleep]);
}

function merged(array $args): array
{
    [$code, $out, $err] = offline('merge', ['--format=json', ...$args]);
    check($code === 0 && $err === '', "merge failed: $code $err");
    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
}

try {
    $a = shard(20, ['A.php' => 8, 'B.php' => 7, 'C.php' => 4]);
    $b = shard(7, ['D.php' => 5]);
    $c = shard(3, ['C.php' => 2]);
    $a['totals']['mem_retained_bytes'] = -5;
    $b['totals']['mem_retained_bytes'] = 1;
    $b['signals']['sleep'][0]['annotation'] = $b['extra'] = 'private_canary';
    $counters = ['calls' => 3, 'inclusive_ns' => 50_000_000, 'annotation' => 'private_canary'];
    $b['signals']['factory_cascade'][] = sig('D.php', 'testOne', 50_000_000) + [
        'by_class' => ['Fixture' => $counters + ['top_level' => 1, 'nested' => 2]],
    ];
    $b['signals']['database_reset'][] = sig('D.php', 'testOne', 50_000_000) + ['events' => ['Migrate' => $counters]];
    $paths = [write('slow job.json', $a), write('fast.json', $b), write('short.json', $c)];
    $doc = merged([...$paths, '--out=all.json']);
    $p = $doc['pipeline'];
    $t = $doc['totals'];
    check($doc['schema'] === 'dawdle/1' && $doc['runner_exit'] === 0 && $doc['warnings'] === [], 'compatible merge');
    check($doc['runner_ns'] === 20_000_000_000 && $p['critical_path_ns'] === $doc['runner_ns']
        && $p['sum_runner_ns'] === 30_000_000_000 && $p['units'] === 3, 'critical path vs summed runner');
    check($p['median_unit_ns'] === 7_000_000_000 && $p['mean_unit_ns'] === 10_000_000_000 && $p['imbalance_ratio'] === 2
        && $p['straggler'] === 'slow job.json' && $p['straggler_unit'] === 1
        && array_column($p['units_summary'], 'is_critical_path') === [true, false, false], 'straggler max / mean');
    check($t['tests'] === 5 && $t['wall_ns'] === 26_000_000_000 && array_sum($t['layers_ns']) === $t['wall_ns']
        && $t['events']['Sleep']['calls'] === 5 && $t['max_sleep_ns'] === 8_000_000_000 && $t['mem_retained_bytes'] === -4,
        'balanced times, signed deltas, nested sums and peaks');
    check($doc['files']['C.php']['max_sleep_ns'] === 4_000_000_000 && $doc['files']['C.php']['tests'] === 2
        && $doc['files']['C.php']['layers_ns']['sleep'] === 6_000_000_000, 'repeated files are indivisible');
    check(array_column($p['lpt']['buckets'], 'files') === [['A.php'], ['B.php'], ['C.php', 'D.php']]
        && $p['lpt']['estimated_max_ns'] === 11_000_000_000, 'LPT, three buckets');
    $plan = merged(['--rebalance', '2', ...$paths])['pipeline']['lpt'];
    check(array_column($plan['buckets'], 'files') === [['A.php', 'D.php'], ['B.php', 'C.php']]
        && $plan['estimated_max_ns'] === 13_000_000_000, 'LPT, two balanced buckets');
    check(array_column($doc['slowest'], 'case_index') === [1, 2, 4, 3, 5]
        && array_column($doc['signals']['sleep'], 'case_index') === [1, 2, 4, 3, 5], 're-ranked identities');
    check($doc['signals']['factory_cascade'][0]['by_class']['Fixture']['nested'] === 2
        && $doc['signals']['database_reset'][0]['events']['Migrate']['calls'] === 3, 'preserve nested counters only');
    check(merged(['all.json', $paths[0]])['totals']['tests'] === 8, 'merged report round trips through merge');
    $json = file_get_contents("$dir/all.json");
    check(!str_contains($json, 'private_canary') && (fileperms("$dir/all.json") & 0077) === 0, 'private output');
    [$rc, $out] = offline('merge', [...$paths, '--format', 'json']);
    check($rc === 0 && $out === $json, 'stdout exactly matches --out');
    check(offline('diff', ['all.json', 'all.json'])[0] === 0, 'aggregate is valid input to diff');
    [$rc, $out] = offline('merge', ['--out', 'human.json', ...$paths]);
    check($rc === 0 && str_contains($out, 'straggler #1 slow job.json') && str_contains($out, 'max / mean) 2.00x')
        && str_contains($out, 'LPT estimate by file: 11.000 s') && file_get_contents("$dir/human.json") === $json, 'human and saved JSON');

    $b['php'] = '8.4.0';
    $b['runner_exit'] = 17;
    $b['totals']['invalid_tests'] = $b['totals']['clipped_tests'] = 1;
    $b['excluded'][] = ['file' => 'Skipped.php', 'method' => 'testSkipped', 'reason' => 'fiber', 'case_index' => 2];
    $b['min_ms'] = 3000;
    $warn = [write('partial.json', $b), $paths[0], $paths[2]];
    $partial = merged($warn);
    check($partial['runner_exit'] === 17 && $partial['php'] === 'mixed' && $partial['min_ms'] === 3000
        && count($partial['signals']['sleep']) === 4 && $partial['excluded'][0]['case_index'] === 2
        && $partial['slowest'][0]['case_index'] === 3, 'partial data, exclusions and minimum exposure');
    [$rc, $out] = offline('merge', $warn);
    foreach (['PHP versions', 'runner_exit', 'invalid_tests', 'clipped_tests', 'min_ms'] as $label) {
        check($rc === 0 && str_contains($out, $label) && str_contains(implode(' ', $partial['warnings']), $label), "warning: $label");
    }
    // Given ten stalls with high combined exposure but short individual calls,
    // when the last shard raises the threshold, the qualifying lead must survive.
    $low = shard(1, ['Slow.php' => 1]);
    $low['min_ms'] = 250;
    $low['signals'] = ['sql_lock_or_stall' => [sig('Slow.php', 'testOne', 500_000_000) + ['max_sql_op_ns' => 250_000_000]]];
    $high = $low;
    $high['min_ms'] = 251;
    $high['signals']['sql_lock_or_stall'][0] = sig('Slow.php', 'testOne', 251_000_000) + ['max_sql_op_ns' => 251_000_000];
    $stalls = merged([...array_fill(0, 10, write('low.json', $low)), write('high.json', $high)]);
    check(array_column($stalls['signals']['sql_lock_or_stall'], 'case_index') === [11], 'single-op threshold before ranking');

    $many = merged(array_fill(0, 5, $paths[0]));
    check(count($many['slowest']) === 10 && array_column($many['signals']['sleep'], 'case_index') === [1, 4, 7, 10, 13, 2, 5, 8, 11, 14], 'bounded, stable ties');
    $empty = report(['tests' => 0, 'invalid_tests' => 1, 'wall_ns' => 0, 'sql_ops' => 0, 'layers_ns' => new stdClass()],
        ['files' => new stdClass(), 'runner_ns' => 0, 'slowest' => [], 'signals' => new stdClass()]);
    $zero = write('zero.json', $empty);
    $emptyDoc = merged([$zero, $zero, '--out', 'empty.json']);
    check($emptyDoc['pipeline']['imbalance_ratio'] === null && $emptyDoc['totals']['invalid_tests'] === 2
        && offline('diff', ['empty.json', 'empty.json'])[0] === 0, 'all excluded, no division by zero');

    foreach ([[], [$paths[0]], ['--format=i', ...$paths], ['--rebalance=0', ...$paths], ['--rebalance', '1.5', ...$paths],
        ['--rebalance=1025', ...$paths], ['--unknown', ...$paths], ['--out', 'all.json', ...$paths], ['--out', $paths[0], ...$paths],
        ['--out', 'missing/all.json', ...$paths], ['file://' . $paths[0], $paths[1]], ['no-file', $paths[1]], [$dir, $paths[1]]] as $args) {
        [$rc, $out, $err] = offline('merge', ['--format=json', ...$args]);
        check($rc === 2 && $out === '' && $err !== '', 'bad invocation: ' . implode(' ', $args));
    }
    check(file_get_contents("$dir/all.json") === $json, 'no overwrite');
    $unbalanced = $a;
    unset($unbalanced['files']['A.php']['layers_ns']);
    foreach (['{', [], $unbalanced, with($a, ['signals', 'sleep', 0, 'collectors'], ['private_canary']),
        with($b, ['signals', 'factory_cascade', 0, 'by_class', 'Fixture', 'nested'], 'private_canary'),
        with($a, ['schema'], 'dawdle/2'), with($a, ['runner_ns'], -1), with($a, ['totals', 'wall_ns'], 5),
        with($a, ['files', 'A.php', 'layers_ns', 'sleep'], 0), with($a, ['totals', 'max_sleep_ns'], 'string'),
        with($a, ['signals', 'sleep', 0, 'case_index'], 12)] as $invalid) {
        [$rc, $out, $err] = offline('merge', ['--format=json', '--out', 'broken.json', $paths[0], write('bad.json', $invalid)]);
        check($rc === 2 && $out === '' && $err !== '' && !file_exists("$dir/broken.json"), 'invalid report fails closed');
    }
    check(!file_exists("$dir/cache") && !file_exists("$dir/missing"), 'no build side effects');
    echo "OK: offline merge, critical path, file LPT, warnings, diff and failure handling\n";
} finally {
    rmtree($dir);
}
