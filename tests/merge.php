<?php
declare(strict_types=1);

require __DIR__ . '/offline.php';

/** Each file stands for one case, all sleeping at one shared site. Times below are in seconds. */
function shard(int $runner, array $durations): array
{
    $files = $slowest = $examples = [];
    foreach ($durations as $path => $seconds) {
        $ns = $seconds * 1_000_000_000;
        $files[$path] = fileMetrics($ns, 1, 1) + ['layers_ns' => ['sleep' => $ns], 'max_sleep_ns' => $ns];
        $case = ['file' => $path, 'method' => 'testOne', 'case_index' => count($files)];
        $slowest[] = $case + ['wall_ns' => $ns];
        $examples[] = $case + ['exposed_ns' => $ns, 'calls' => 1];
    }
    $wall = array_sum($durations) * 1_000_000_000;
    $n = count($files);
    $sleep = ['cases' => $n, 'files' => $n, 'calls' => $n]
        + finding('sleep', $wall, ['pattern' => 'fixed', 'site' => 'src/Wait.php:3', 'packages' => ['acme/retry']], array_slice($examples, 0, 3));
    return report(['tests' => $n, 'sql_ops' => $n, 'wall_ns' => $wall, 'layers_ns' => ['sleep' => $wall],
        'sleeps' => $n, 'max_sleep_ns' => max($durations) * 1_000_000_000,
        'events' => ['Sleep' => ['calls' => $n, 'inclusive_ns' => $wall]]],
        ['runner_ns' => $runner * 1_000_000_000, 'slowest' => $slowest], $files, [$sleep]);
}

/** Work outside cases in one process, all of it waiting on a child. */
function outside(int $ns, string $site, array $packages): array
{
    return ['wall_ns' => $ns, 'before_first_ns' => $ns, 'between_ns' => 0, 'after_last_ns' => 0, 'layers_ns' => ['process' => $ns],
        'events' => ['Wait' => ['calls' => 1, 'inclusive_ns' => $ns]], 'sql_ops' => 0, 'spawns' => 1, 'max_wait_ns' => $ns,
        'max_wait_site' => $site, 'max_wait_packages' => $packages];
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
    $b['findings'][0]['annotation'] = $b['findings'][0]['examples'][0]['annotation'] = $b['extra'] = 'private_canary';
    $counters = ['calls' => 3, 'inclusive_ns' => 50_000_000, 'annotation' => 'private_canary'];
    $b['findings'][] = finding('factory_cascade', 50_000_000, ['factory' => 'Fixture'], [['file' => 'D.php', 'method' => 'testOne',
        'case_index' => 1, 'exposed_ns' => 50_000_000, 'by_class' => ['Fixture' => $counters + ['top_level' => 1, 'nested' => 2]]]]);
    // Since 0.4.0 a class also reports the time it was built for other factories.
    $c['findings'][] = finding('factory_cascade', 40_000_000, ['factory' => 'Post'], [['file' => 'C.php', 'method' => 'testOne',
        'case_index' => 1, 'exposed_ns' => 40_000_000, 'by_class' => ['Post' => ['top_level' => 1, 'nested' => 0, 'calls' => 1,
            'inclusive_ns' => 60_000_000, 'nested_ns' => 0], 'User' => ['top_level' => 0, 'nested' => 2, 'calls' => 2,
            'inclusive_ns' => 40_000_000, 'nested_ns' => 40_000_000, 'annotation' => 'private_canary']]]]);
    // The rows of one data set that two shards ran add up; the advice is written again from the sums.
    $rows = static fn(int $cases, string $file): array => ['cases' => $cases, 'wall_ns' => $cases * 10_000_000, 'body_sql_ops' => 0, 'body_requests' => 0]
        + finding('dataset_churn', $cases * 8_000_000, ['site' => 'tests/RulesTest.php::testRules'],
            [['file' => $file, 'method' => 'testRules', 'case_index' => 1, 'exposed_ns' => $cases * 8_000_000, 'wall_ns' => $cases * 10_000_000,
                'body_sql_ops' => 0, 'body_requests' => 0]], 'laravel');
    $a['findings'][] = $rows(10, 'A.php');
    $c['findings'][] = $rows(15, 'C.php');
    // Hotspots on whole layers depend on the merged totals: recomputed, never added.
    $a['findings'][] = ['kind' => 'hotspot', 'layer' => 'sleep', 'exposed_ns' => 19_000_000_000, 'files' => 3, 'framework' => 'generic',
        'advice' => 'No specific cause found.', 'top_files' => [['file' => 'A.php', 'layer_ns' => 8_000_000_000, 'tests' => 1]]];
    $a['outside'] = outside(2_000_000_000, 'tests/bootstrap.php:4', ['symfony/process']);
    $b['outside'] = outside(3_000_000_000, 'tests/bootstrap.php:9', ['laravel/framework']);
    $paths = [write('slow job.json', $a), write('fast.json', $b), write('short.json', $c)];
    $doc = merged([...$paths, '--out=all.json']);
    $p = $doc['pipeline'];
    $t = $doc['totals'];
    check($doc['schema'] === 'dawdle/2' && $doc['runner_exit'] === 0 && $doc['warnings'] === [], 'compatible merge');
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
    check(array_column($doc['slowest'], 'case_index') === [1, 2, 4, 3, 5], 're-ranked identities');
    // One site in every shard is one finding of the merged suite.
    $sleep = array_values(array_filter($doc['findings'], static fn(array $f): bool => $f['kind'] === 'sleep'));
    check(count($sleep) === 1 && $sleep[0]['site'] === 'src/Wait.php:3' && $sleep[0]['packages'] === ['acme/retry']
        && $sleep[0]['cases'] === 5 && $sleep[0]['exposed_ns'] === 26_000_000_000 && $sleep[0]['calls'] === 5
        && $sleep[0]['files'] === 5 && array_column($sleep[0]['examples'], 'case_index') === [1, 2, 4]
        && array_column($sleep[0]['examples'], 'file') === ['A.php', 'B.php', 'D.php'], 'findings re-aggregate across shards');
    check(str_contains($sleep[0]['advice'], 'acme/retry') && $doc['frameworks'] === [], 'advice written again');
    $cascade = array_values(array_filter($doc['findings'], static fn(array $f): bool => $f['kind'] === 'factory_cascade'));
    check($cascade[0]['examples'][0]['by_class']['Fixture']['nested'] === 2 && $cascade[0]['examples'][0]['case_index'] === 4
        && $cascade[0]['factory'] === 'Fixture', 'preserve nested counters only');
    $classes = array_column($cascade, null, 'factory');
    check(!isset($classes['Fixture']['examples'][0]['by_class']['Fixture']['nested_ns']), 'a 0.3 shard without nested_ns still merges');
    check($classes['Post']['examples'][0]['by_class']['User'] === ['top_level' => 0, 'nested' => 2, 'calls' => 2,
        'inclusive_ns' => 40_000_000, 'nested_ns' => 40_000_000] && $classes['Post']['examples'][0]['by_class']['Post']['nested_ns'] === 0,
        'nested_ns survives the merge');
    $dataset = array_values(array_filter($doc['findings'], static fn(array $f): bool => $f['kind'] === 'dataset_churn'));
    check(count($dataset) === 1 && $dataset[0]['site'] === 'tests/RulesTest.php::testRules' && $dataset[0]['cases'] === 25
        && $dataset[0]['exposed_ns'] === 200_000_000 && $dataset[0]['wall_ns'] === 250_000_000 && $dataset[0]['body_sql_ops'] === 0
        && $dataset[0]['framework'] === 'laravel' && str_contains($dataset[0]['advice'], 'runs 25 rows and spends 80% of their time'),
        'the rows of a data set add up across shards');
    check(!array_filter($doc['findings'], static fn(array $f): bool => isset($f['top_files'])), 'layer hotspots recomputed');
    $o = $doc['outside'];
    check($o['wall_ns'] === 5_000_000_000 && $o['layers_ns']['process'] === 5_000_000_000 && $o['spawns'] === 2
        && $o['events']['Wait']['calls'] === 2 && $o['max_wait_ns'] === 3_000_000_000
        && $o['max_wait_site'] === 'tests/bootstrap.php:9' && $o['max_wait_packages'] === ['laravel/framework'], 'outside summed');
    check(merged(['all.json', $paths[0]])['totals']['tests'] === 8, 'merged report round trips through merge');
    $json = file_get_contents("$dir/all.json");
    check(!str_contains($json, 'private_canary') && (fileperms("$dir/all.json") & 0777) === (0666 & ~umask()), 'safe output under caller umask');
    [$rc, $out] = offline('merge', [...$paths, '--format', 'json']);
    check($rc === 0 && $out === $json, 'stdout exactly matches --out');
    check(offline('diff', ['all.json', 'all.json'])[0] === 0, 'aggregate is valid input to diff');
    [$rc, $out] = offline('merge', ['--out', 'human.json', ...$paths]);
    check($rc === 0 && str_contains($out, 'straggler #1 slow job.json') && str_contains($out, 'max / mean) 2.00x')
        && str_contains($out, 'LPT estimate by file: 11.000 s') && file_get_contents("$dir/human.json") === $json, 'human and saved JSON');
    check(preg_match('~^Another 5\.0 s ran outside the tests, 5\.0 s of it before the first one\.\nLongest wait: tests/bootstrap\.php:9\n'
        . '.*^START HERE\n  Tests sleeping: 26\.0 s, 100\.0% of test time\n~ms', $out) === 1, 'human merge shows the work outside tests first');
    check(array_slice(array_keys($doc), array_search('totals', array_keys($doc), true), 4) === ['totals', 'outside', 'excluded', 'findings'],
        'merged summary first');

    // Text from a shard is data: control codes never reach the terminal.
    $hostile = with(with($c, ['findings', 0, 'site'], "src/\e[31mWait.php:3"), ['findings', 0, 'packages'], ['acme/\e[31mretry']);
    $hostile['findings'][0]['examples'][0]['method'] = "test\e[31m";
    [$rc, $out] = offline('merge', [write('hostile.json', $hostile), $paths[1]]);
    check($rc === 0 && !str_contains($out, "\e") && str_contains($out, 'src/?[31mWait.php:3'), 'terminal output has no control codes');
    // The shard name and the split too, keeping valid UTF-8. APFS refuses names that are not.
    $byte = PHP_OS_FAMILY === 'Darwin' ? "\u{9b}" : "\xe9";
    $named = write("Ñ\e$byte.json", shard(9, ["tests/Ñ\e\u{9b}Test.php" => 8]));
    [$rc, $out] = offline('merge', [$named, $paths[1]]);
    check($rc === 0 && str_contains($out, "| straggler #1 Ñ??.json\n") && str_contains($out, "| largest: tests/Ñ??Test.php\n")
        && !str_contains($out, "\e") && preg_match('//u', $out) === 1, 'clean shard and file names');
    $b['php'] = '8.4.0';
    $b['runner_exit'] = 17;
    $b['totals']['invalid_tests'] = $b['totals']['clipped_tests'] = 1;
    $b['totals']['clipped_limits'] = ['sql_templates' => 1];
    $b['excluded'][] = ['file' => 'Skipped.php', 'method' => 'testSkipped', 'reason' => 'fiber', 'case_index' => 2];
    $b['min_ms'] = 3000;
    $warn = [write('partial.json', $b), $paths[0], $paths[2]];
    $partial = merged($warn);
    check($partial['runner_exit'] === 17 && $partial['php'] === 'mixed' && $partial['min_ms'] === 3000
        && array_column($partial['findings'][0]['examples'], 'case_index') === [3, 4, 1] && $partial['excluded'][0]['case_index'] === 2
        && $partial['slowest'][0]['case_index'] === 3 && $partial['totals']['clipped_limits'] === ['sql_templates' => 1],
        'partial data, exclusions and minimum exposure');
    [$rc, $out] = offline('merge', $warn);
    foreach (['PHP versions', 'runner_exit', 'invalid_tests', 'clipped_tests', 'min_ms'] as $label) {
        check($rc === 0 && str_contains($out, $label) && str_contains(implode(' ', $partial['warnings']), $label), "warning: $label");
        check(strpos($out, $label) < strpos($out, 'START HERE'), "warning before the first finding: $label");
    }
    // The highest threshold applies to the merged suite total: stalls below it in every shard add up above it.
    $stall = static fn(float $min): array => ['min_ms' => $min, 'findings' => [['stalled_ops' => 1, 'max_sql_op_ns' => 300_000_000]
        + finding('slow_sql', 300_000_000, ['site' => 'src/Repo.php:7'], [['file' => 'Slow.php', 'method' => 'testOne',
            'case_index' => 1, 'exposed_ns' => 300_000_000]])]] + shard(1, ['Slow.php' => 1]);
    $stalls = merged([...array_fill(0, 10, write('low.json', $stall(250))), write('high.json', $stall(1000))]);
    $slow = array_values(array_filter($stalls['findings'], static fn(array $f): bool => $f['kind'] === 'slow_sql'));
    check($stalls['min_ms'] === 1000 && count($slow) === 1 && $slow[0]['cases'] === 11 && $slow[0]['exposed_ns'] === 3_300_000_000
        && $slow[0]['stalled_ops'] === 11 && $slow[0]['max_sql_op_ns'] === 300_000_000, 'threshold on the merged total');

    $many = merged(array_fill(0, 5, $paths[0]));
    check(count($many['slowest']) === 10 && $many['findings'][0]['cases'] === 15
        && array_column($many['findings'][0]['examples'], 'case_index') === [1, 4, 7], 'bounded, stable ties');
    // CPU adds up like case time, in the suite and in each file. A shard that did not measure it leaves no partial sum.
    $measured = [write('cpu-a.json', cpuReport(3_000_000_000, 2_000_000_000, 5)), write('cpu-b.json', cpuReport(1_000_000_000, 500_000_000, 7))];
    $cpu = merged([...$measured, '--out', 'cpu.json']);
    foreach ([$cpu['totals'], $cpu['files']['tests/A.php']] as $sum) {
        check($sum['cpu_ns'] === 2_500_000_000 && $sum['child_cpu_ns'] === 12 && $cpu['warnings'] === [], 'CPU summed');
    }
    $mixed = merged([$paths[1], ...$measured]);
    check(!isset($mixed['totals']['cpu_ns']) && !isset($mixed['totals']['child_cpu_ns']) && !str_contains(json_encode($mixed['files']), 'cpu_ns')
        && $mixed['warnings'] === ['CPU time left out: not measured in shard 1.'], 'no partial CPU');
    $empty = report(['tests' => 0, 'invalid_tests' => 1, 'wall_ns' => 0, 'sql_ops' => 0, 'layers_ns' => new stdClass()],
        ['files' => new stdClass(), 'runner_ns' => 0, 'slowest' => [], 'findings' => []]);
    $zero = write('zero.json', $empty);
    $emptyDoc = merged([$zero, $zero, '--out', 'empty.json']);
    check(merged([$zero, $measured[0]])['totals']['cpu_ns'] === 2_000_000_000, 'a shard without valid cases has no CPU to miss');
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
    foreach (['{', [], $unbalanced, with($a, ['findings', 0, 'collectors'], [1]),
        with($b, ['findings', 1, 'examples', 0, 'by_class', 'Fixture', 'nested'], 'private_canary'),
        with($c, ['findings', 1, 'examples', 0, 'by_class', 'User', 'nested_ns'], -1),
        with($c, ['findings', 1, 'examples', 0, 'by_class', 'User', 'nested_ns'], null),
        with($a, ['schema'], 'dawdle/1'), with($a, ['findings', 0, 'kind'], null), with($a, ['runner_ns'], -1), with($a, ['totals', 'wall_ns'], 5),
        with($a, ['files', 'A.php', 'layers_ns', 'sleep'], 0), with($a, ['totals', 'max_sleep_ns'], 'string'),
        with($a, ['findings', 0, 'examples', 0, 'case_index'], 12)] as $invalid) {
        [$rc, $out, $err] = offline('merge', ['--format=json', '--out', 'broken.json', $paths[0], write('bad.json', $invalid)]);
        check($rc === 2 && $out === '' && $err !== '' && !file_exists("$dir/broken.json"), 'invalid report fails closed');
    }
    // Outside work is summed like case time, so it must balance like it, and its wait caller is text.
    foreach ([with($a, ['outside'], 5), with($a, ['outside', 'layers_ns', 'process'], 1), with($a, ['outside', 'before_first_ns'], 1),
        with($a, ['outside', 'between_ns'], -1), with($a, ['outside', 'max_wait_site'], ['tests/bootstrap.php:4']),
        with($a, ['outside', 'max_wait_packages'], 'symfony/process'), with($a, ['outside', 'max_wait_packages'], [7]), with($a, ['outside', 'max_wait_ns'], null)] as $invalid) {
        [$rc, $out, $err] = offline('merge', ['--format=json', $paths[1], write('bad.json', $invalid)]);
        check($rc === 2 && $out === '' && str_contains($err, 'outside block'), 'invalid outside block fails closed');
    }
    check(!file_exists("$dir/cache") && !file_exists("$dir/missing"), 'no build side effects');

    // Database drivers head the merged report as a sorted union; shards from 0.5.0 name none and still merge.
    check($doc['database_drivers'] === [], '0.5.0 shards name no drivers');
    $mysql = write('mysql.json', ['database_drivers' => ['mysqli', 'pgsql']] + $a);
    $sqlite = write('sqlite.json', ['database_drivers' => ['mysqli', 'sqlite']] + $c);
    $named = merged([$mysql, $sqlite, $paths[1]]);
    check($named['database_drivers'] === ['mysqli', 'pgsql', 'sqlite']
        && array_slice(array_keys($named), array_search('frameworks', array_keys($named), true), 3) === ['frameworks', 'database_drivers', 'totals'],
        'drivers merged after frameworks');
    [$rc, $out] = offline('merge', [$mysql, $sqlite]);
    check($rc === 0 && str_contains($out, "Database drivers: mysqli, pgsql, sqlite\n"), 'human merge names the drivers');
    foreach (['mysql', ['My SQL'], [1], ['mysql', null]] as $drivers) {
        [$rc, $out, $err] = offline('merge', ['--format=json', $paths[1], write('bad.json', ['database_drivers' => $drivers] + $a)]);
        check($rc === 2 && $out === '' && str_contains($err, 'database_drivers'), 'invalid drivers fail closed');
    }
    // Excluded cases by reason add up, unless a shard from 0.5.0 left its own uncounted.
    $excluding = static fn(array $reasons): array => with(with(with($c, ['totals', 'invalid_tests'], array_sum($reasons)),
        ['totals', 'excluded_by_reason'], $reasons), ['excluded'], array_map(static fn(int $i, string $reason): array => ['file' => 'X.php',
        'method' => "test$i", 'reason' => $reason, 'case_index' => $i + 2], array_keys(array_keys($reasons)), array_keys($reasons)));
    $counted = write('counted.json', $excluding(['fiber' => 1, 'depth' => 1]));
    check(merged([$counted, $counted])['totals']['excluded_by_reason'] === ['depth' => 2, 'fiber' => 2], 'reasons add up across shards');
    $uncounted = with($c, ['totals', 'invalid_tests'], 1);
    $uncounted['excluded'] = [['file' => 'X.php', 'method' => 'testOld', 'reason' => 'fiber', 'case_index' => 2]];
    $mixed = merged([$counted, write('uncounted.json', $uncounted)]);
    check($mixed['totals']['invalid_tests'] === 3 && !isset($mixed['totals']['excluded_by_reason']), 'a partial count by reason is dropped');
    [$rc, $out, $err] = offline('merge', ['--format=json', $paths[1], write('bad.json', with($excluding(['fiber' => 1]),
        ['totals', 'excluded_by_reason', 'fiber'], 2))]);
    check($rc === 2 && str_contains($err, 'excluded_by_reason'), 'reasons must add up to invalid_tests');
    // All four cases collect, but the second shard's entire profiler group falls below 1 ms.
    $profile = static fn(int $cases, int $ns): array => report([
        'tests' => $cases, 'symfony_profiler_cases' => $cases,
        'events' => ['SymfonyProfiler' => ['calls' => $cases, 'inclusive_ns' => $ns]],
        'layers_ns' => ['profiler' => $ns, 'body' => 1_000_000_000 - $ns],
    ], ['min_ms' => 1], ['tests/A.php' => fileMetrics(1_000_000_000, 100, $cases)
        + ['layers_ns' => ['profiler' => $ns, 'body' => 1_000_000_000 - $ns]]],
        $ns < 1_000_000 ? [] : [finding('profiler_in_test', $ns, ['collectors' => ['SymfonyProfiler']])]);
    $above = write('above.json', $profile(1, 2_000_000));
    $below = $profile(3, 300_000);
    $combined = merged([$above, write('below.json', $below)]);
    $hint = array_column($combined['findings'], 'advice', 'kind')['profiler_in_test'];
    check(!str_contains($hint, 'minority') && $combined['totals']['symfony_profiler_cases'] === 4,
        'profiler coverage survives filtering on the second shard');
    [$rc, , $err] = offline('merge', ['--format=json', $above, write('bad-count.json', with($below, ['totals', 'symfony_profiler_cases'], 4))]);
    check($rc === 2 && str_contains($err, 'symfony_profiler_cases'), 'profiler coverage cannot exceed the number of cases');
    unset($below['totals']['symfony_profiler_cases']);
    $legacy = merged([$above, write('legacy.json', $below)]);
    $hint = array_column($legacy['findings'], 'advice', 'kind')['profiler_in_test'];
    check(!str_contains($hint, 'minority') && !isset($legacy['totals']['symfony_profiler_cases']),
        'an older shard cannot establish profiler coverage');
    // Password hashing: a shard from 0.6.x located framework hashing at each call site, one from 0.7.0 by scope with
    // its sites on the examples and the highest cost. Both merge into one finding; a direct call keeps its own site.
    $case = static fn(string $file, int $index, int $ns, array $extra = []): array
        => ['file' => $file, 'method' => 'testOne', 'case_index' => $index, 'exposed_ns' => $ns] + $extra;
    $direct = finding('password_hashing', 30_000_000, ['scope' => 'app', 'site' => 'src/Legacy.php:3'], [$case('C.php', 3, 30_000_000)], 'laravel');
    $old = with(shard(3, ['A.php' => 1, 'B.php' => 1, 'C.php' => 1]), ['findings'], [
        finding('password_hashing', 40_000_000, ['scope' => 'app', 'site' => 'src/Users.php:12', 'packages' => ['laravel/framework']],
            [$case('A.php', 1, 40_000_000)], 'laravel'),
        finding('password_hashing', 20_000_000, ['scope' => 'app', 'site' => 'src/Teams.php:8', 'packages' => ['laravel/framework']],
            [$case('B.php', 2, 20_000_000)], 'laravel'),
        $direct]);
    $new = with(shard(3, ['A.php' => 1, 'B.php' => 1, 'C.php' => 1]), ['findings'], [
        ['max_cost' => 12] + finding('password_hashing', 70_000_000, ['scope' => 'app'], [
            $case('A.php', 1, 50_000_000, ['site' => 'src/Users.php:12', 'max_cost' => 12]),
            $case('B.php', 2, 20_000_000, ['site' => 'src/Teams.php:8', 'max_cost' => 10])], 'laravel'),
        $direct]);
    [$oldPath, $newPath] = [write('hash-old.json', $old), write('hash-new.json', $new)];
    $hashing = array_values(array_filter(merged([$oldPath, $newPath])['findings'], static fn(array $f): bool => $f['kind'] === 'password_hashing'));
    $byPlace = array_column($hashing, null, 'site');
    $grouped = $hashing[array_search(null, array_map(static fn(array $f): ?string => $f['site'] ?? null, $hashing), true)];
    $sites = array_column($grouped['examples'], 'site');
    sort($sites);
    check(count($hashing) === 2 && !isset($grouped['packages']) && $grouped['cases'] === 4 && $grouped['exposed_ns'] === 130_000_000
        && $grouped['max_cost'] === 12 && $sites === ['src/Teams.php:8', 'src/Users.php:12', 'src/Users.php:12']
        && str_starts_with($grouped['advice'], 'Observed bcrypt cost 12 in tests (cost 4 is ~256x faster).')
        && $byPlace['src/Legacy.php:3']['cases'] === 2 && !isset($byPlace['src/Legacy.php:3']['max_cost'])
        && str_starts_with($byPlace['src/Legacy.php:3']['advice'], 'password_hash() runs at the site without'), 'hashing merges by scope across versions');
    // diff matches the sites of a 0.6.x report to the scope of a 0.7.0 one: 60 ms -> 70 ms is no change, the direct site is matched.
    [$rc, $out, $err] = offline('diff', ['--format=json', $oldPath, $newPath]);
    $changes = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['findings'];
    check($rc === 0 && $err === '' && $changes === [], 'diff matches framework hashing across versions');
    [$rc, $out] = offline('diff', ['--format=json', $oldPath, write('hash-more.json', with($new, ['findings', 0, 'exposed_ns'], 140_000_000))]);
    $changes = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['findings'];
    check($rc === 0 && count($changes) === 1 && $changes[0]['status'] === 'increased' && !isset($changes[0]['site'])
        && $changes[0]['exposed_ns']['base'] === 60_000_000 && !isset($changes[0]['cases']),
        'diff sums 0.6.x hashing sites');
    [$rc, $out] = offline('diff', ['--format=json', $newPath, write('hash-fixed.json', with($new, ['findings'], [$new['findings'][0]]))]);
    $changes = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['findings'];
    check($rc === 0 && count($changes) === 1 && $changes[0]['status'] === 'resolved' && $changes[0]['site'] === 'src/Legacy.php:3',
        'diff keeps direct hashing sites');
    foreach ([['max_cost', -1], ['max_cost', '12'], ['max_cost', 3], ['max_cost', 32], ['max_cost', 70],
        ['max_time_cost', 0], ['max_time_cost', '2'], ['max_time_cost', -1]] as [$field, $cost]) {
        [$rc, , $err] = offline('merge', ['--format=json', $newPath, write('bad.json', with($new, ['findings', 0, $field], $cost))]);
        check($rc === 2 && $err !== '', "invalid $field fails closed");
    }
    // A library that asks for collections is one finding: its examples keep the lines that led to it, and the suite its totals.
    $asked = with(shard(3, ['A.php' => 1]), ['findings'], [['calls' => 12] + finding('explicit_gc', 30_000_000, ['packages' => ['acme/sleeper']],
        [$case('A.php', 1, 30_000_000, ['calls' => 12, 'site' => 'tests/A.php:24'])])]);
    $asked['totals'] += ['explicit_gc_calls' => 12, 'explicit_gc_ns' => 30_000_000];
    $path = write('asked.json', $asked);
    $m = merged([$path, $path]);
    check($m['findings'][1]['calls'] === 24 && array_column($m['findings'][1]['examples'], 'site') === ['tests/A.php:24', 'tests/A.php:24']
        && $m['totals']['explicit_gc_ns'] === 60_000_000, 'examples of explicit_gc keep their site');
    // The versions that measured: one, several or an old report that does not say.
    $versioned = static fn(string $v): string => write("v$v.json", ['dawdle_version' => $v] + $asked);
    $same = merged([$versioned('0.9.1'), $versioned('0.9.1')]);
    check($same['dawdle_version'] === '0.9.1' && !str_contains(json_encode($same['warnings']), 'Dawdle versions'), 'one version');
    check($m['dawdle_version'] === 'unknown' && !str_contains(json_encode($m['warnings']), 'Dawdle versions'), 'no version anywhere');
    foreach ([[$versioned('0.9.1'), $versioned('0.9.2')], [$path, $versioned('0.9.1')]] as $paths) {
        $mixed = merged($paths);
        check($mixed['dawdle_version'] === 'mixed' && str_contains(json_encode($mixed['warnings']), 'Dawdle versions differ'), 'mixed versions');
    }
    // Flat factory loops of one file add up across shards and keep their largest case; diff tells them apart by file.
    $loop = static fn(array $x): array => ['calls' => $x['calls'], 'max_builds' => $x['max_builds']]
        + finding('factory_loop', $x['exposed_ns'], ['file' => $x['file']], [$x], 'laravel');
    $first = with(shard(3, ['A.php' => 1, 'B.php' => 1]), ['findings'], [$loop($case('A.php', 1, 30_000_000, ['calls' => 25, 'max_builds' => 25]))]);
    $second = with(shard(3, ['A.php' => 1, 'B.php' => 1]), ['findings'], [$loop($case('A.php', 1, 50_000_000, ['calls' => 40, 'max_builds' => 40])),
        $loop($case('B.php', 2, 10_000_000, ['calls' => 20, 'max_builds' => 20]))]);
    [$firstPath, $secondPath] = [write('loop-first.json', $first), write('loop-second.json', $second)];
    $loops = array_column(array_filter(merged([$firstPath, $secondPath])['findings'], static fn(array $f): bool => $f['kind'] === 'factory_loop'),
        null, 'file');
    check(count($loops) === 2 && $loops['A.php']['cases'] === 2 && $loops['A.php']['calls'] === 65 && $loops['A.php']['max_builds'] === 40
        && $loops['A.php']['exposed_ns'] === 80_000_000 && $loops['A.php']['framework'] === 'laravel'
        && str_starts_with($loops['A.php']['advice'], 'A case makes up to 40 separate factory builds without children.')
        && $loops['B.php']['max_builds'] === 20, 'factory loops merge by file');
    [$rc, $out, $err] = offline('diff', ['--format=json', $firstPath, $secondPath]);
    $changes = array_column(json_decode($out, true, flags: JSON_THROW_ON_ERROR)['findings'], null, 'file');
    check($rc === 0 && $err === '' && count($changes) === 2 && $changes['A.php']['kind'] === 'factory_loop'
        && $changes['A.php']['status'] === 'increased' && $changes['A.php']['exposed_ns']['delta'] === 20_000_000
        && $changes['B.php']['status'] === 'new', 'diff matches factory loops by file');
    foreach ([-1, '20', null] as $builds) {
        $bad = $builds === null ? array_diff_key($second['findings'][0], ['max_builds' => true]) : with($second['findings'][0], ['max_builds'], $builds);
        [$rc, , $err] = offline('merge', ['--format=json', $firstPath, write('bad.json', with($second, ['findings'], [$bad]))]);
        check($rc === 2 && $err !== '', 'invalid factory loop builds fail closed');
    }
    echo "OK: offline merge, critical path, file LPT, warnings, diff and failure handling\n";
} finally {
    rmtree($dir);
}
