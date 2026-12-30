<?php
declare(strict_types=1);

// Offline acceptance tests for `bin/dawdle diff`. Run with `php -n tests/diff.php`.
require __DIR__ . '/offline.php';
require dirname(__DIR__) . '/src/findings.php';
require dirname(__DIR__) . '/src/diff.php';

function dawdle(array $args, array $env = [], ?string $cwd = null): array
{
    return offline('diff', $args, $env, $cwd);
}

/** Diff two documents as JSON; returns the decoded result and exit status. */
function jdiff(array|string $base, array|string $head, array $args = []): array
{
    [$code, $out, $err] = dawdle([...$args, '--format=json', write('base.json', $base), write('head.json', $head)]);
    $j = json_decode($out, true);
    check(is_array($j), "Not JSON (exit $code): $out $err ");
    return [$j, $code];
}

function metric(array $j, string ...$path): array
{
    foreach ($path as $k) {
        check(is_array($j) && array_key_exists($k, $j), 'Missing ' . implode('.', $path));
        $j = $j[$k];
    }
    $keys = array_keys($j);
    sort($keys);
    check($keys === ['base', 'delta', 'head', 'pct'], 'Bad metric ' . implode('.', $path));
    return $j;
}

function verdict(int $bw, int $hw, int $bs, int $hs, array $args = []): array
{
    [$j, $code] = jdiff(report(['wall_ns' => $bw, 'sql_ops' => $bs]), report(['wall_ns' => $hw, 'sql_ops' => $hs]),
        ['--fail-on-regression', ...$args]);
    check($code === ($j['regressions'] ? 1 : 0), 'gate exit code');
    return $j['regressions'];
}

/** Changes between two sets of findings, keyed by kind and site. */
function changes(array $base, array $head): array
{
    $doc = static fn(array $findings): array => report(['tests' => 10], ['min_ms' => 0, 'slowest' => []],
        ['a.php' => fileMetrics(1_000_000_000, 100, 10)], $findings);
    [$j] = jdiff($doc($base), $doc($head));
    $r = [];
    foreach ($j['findings'] as $f) {
        $r[$f['kind'] . '|' . ($f['layer'] ?? '') . '|' . ($f['site'] ?? json_encode(array_map(array_keys(...), $f['sites'] ?? []))) . implode(' ', $f['packages'] ?? [])] = $f;
    }
    return $r;
}

/** A sleep finding at a.php:$line over $cases cases. */
function at(int $line, int $ns, int $cases = 1, array $where = []): array
{
    $examples = [];
    for ($i = 1; $i <= min($cases, 3); $i++) {
        $examples[] = ['file' => 'a.php', 'method' => "test$line", 'case_index' => $i, 'exposed_ns' => intdiv($ns, $cases)];
    }
    return ['cases' => $cases] + finding('sleep', $ns, array_replace(['pattern' => 'fixed', 'site' => "a.php:$line"], $where), $examples);
}

// Keep the cases and totals identical. Only the given findings are absent from
// the baseline, so even sub-millisecond exposures must appear as new.
function compareIntegrationReport(string $head, array $kinds): void
{
    global $dir;
    $base = json_decode(file_get_contents($head), flags: JSON_THROW_ON_ERROR);
    $label = static fn(stdClass $f): string => $f->kind . (isset($f->layer) ? " $f->layer" : '');
    $identity = static fn(stdClass $f): string => json_encode(Dawdle\findingIdentity($f), JSON_THROW_ON_ERROR);
    $expected = $kept = $removed = [];
    foreach ($base->findings as $f) {
        if (in_array($label($f), $kinds, true) && !isset($f->top_files)) {
            $expected[$identity($f)] = $f->exposed_ns;
            $removed[] = $label($f);
        } else {
            $kept[] = $f;
        }
    }
    $missing = array_diff($kinds, $removed);
    check(!$missing, 'Missing ' . implode(', ', $missing) . " in $head");
    $base->findings = $kept;
    $path = write('before.json', json_encode($base, JSON_THROW_ON_ERROR));
    $out = "$dir/" . basename($head);
    [$code, $human, $err] = dawdle(['--fail-on-regression', '--out', $out, $path, $head]);
    check($code === 0, "diff failed on $head: $err");
    $diff = json_decode(file_get_contents($out), flags: JSON_THROW_ON_ERROR);
    check($diff->schema === 'dawdle-diff/2' && !$diff->warnings && !$diff->regressions
        && count($diff->findings) === count($expected), "Unexpected changes for $head");
    foreach ($diff->findings as $index => $change) {
        $key = $identity($change);
        check($change->status === 'new' && $change->exposed_ns->delta === ($expected[$key] ?? null), $key);
        if ($index < 5) {
            check(str_contains($human, "new {$label($change)} "), $key);
        }
        unset($expected[$key]);
    }
}

$ms = 1_000_000;
try {
    if (isset($argv[1])) {
        compareIntegrationReport("$argv[1]/DoctrineReadsTest.json", ['repeated_reads', 'lazy_loading']);
        compareIntegrationReport("$argv[1]/LaravelReadsTest.json", ['repeated_reads', 'lazy_loading']);
        compareIntegrationReport("$argv[1]/FoundryCascadeTest.json", ['factory_cascade']);
        compareIntegrationReport("$argv[1]/LaravelCascadeTest.json", ['factory_cascade']);
        compareIntegrationReport("$argv[1]/LaravelFactoryLoopTest.json", ['factory_loop']);
        compareIntegrationReport("$argv[1]/FoundryFactoryLoopTest.json", ['factory_loop']);
        compareIntegrationReport("$argv[1]/InfrastructureTest.json", ['hotspot crypto_kdf', 'hotspot filesystem_scan']);
        compareIntegrationReport("$argv[1]/TransportTest.json", ['outbound_http', 'hotspot redis']);
        compareIntegrationReport("$argv[1]/SideEffectsTest.json", ['hotspot mailer', 'hotspot blade', 'hotspot bus']);
        echo "OK: diff of ORM, factory and infrastructure findings from real reports\n";
    }
    // Offline launcher, help, argument errors.
    [$c, $o] = dawdle(['--help']);
    check($c === 0 && str_contains($o, '--fail-on-regression') && str_contains($o, 'diff'), 'help');
    foreach ([[], ['a.json'], ['a', 'b', 'c'], ['--bogus', 'a', 'b'], ['--format=xml', 'a', 'b'],
        ['--max-wall-pct', 'x', 'a', 'b'], ['--max-wall-pct=-1', 'a', 'b'], ['--min-wall-delta-ms', 'abc', 'a', 'b'],
        ['--max-sql-pct', '', 'a', 'b'], ['--min-sql-delta=-5', 'a', 'b'], ['--max-sql-pct=nan', 'a', 'b'],
        ['--min-sql-delta'], ['--out', "$dir/o.json"]] as $a) {
        [$c, $o, $e] = dawdle($a);
        check($c === 2 && $o === '' && $e !== '', 'Usage error expected: ' . implode(' ', $a) . " got $c");
    }
    check(!file_exists("$dir/o.json") && !file_exists("$dir/cache") && !file_exists("$dir/missing"), 'diff must not build or cache');

    // Same report: no change, comparable, schema shape.
    [$j, $c] = jdiff(report(), report(), ['--fail-on-regression']);
    check($c === 0 && $j['schema'] === 'dawdle-diff/2' && $j['warnings'] === [] && $j['regressions'] === [], 'identical');
    foreach (['wall_ns', 'runner_ns', 'sql_ops', 'factory_sql_ops', 'sleeps', 'gc_calls', 'kernel_inits'] as $k) {
        $m = metric($j, 'totals', $k);
        check($m['delta'] === 0 && ($m['pct'] === 0 || $m['pct'] === 0.0), "totals.$k");
    }
    check($j['findings'] === [], 'no findings when identical');
    check(array_keys($j['files']) !== [] && $j['files']['tests/A.php']['status'] === 'matched', 'files matched');

    // Real improvement, regression and noise with default thresholds.
    [$j, $c] = jdiff(report(), report(['wall_ns' => 800 * $ms, 'sql_ops' => 70]), ['--fail-on-regression']);
    check($c === 0 && $j['regressions'] === [], 'improvement passes the gate');
    $m = metric($j, 'totals', 'wall_ns');
    check($m['base'] === 1_000_000_000 && $m['head'] === 800 * $ms && $m['delta'] === -200 * $ms && abs($m['pct'] + 20) < 1e-9, 'improvement metric');
    check(metric($j, 'totals', 'sql_ops')['delta'] === -30, 'sql improvement delta');

    $head = report(['wall_ns' => 1_200_000_000, 'sql_ops' => 130]);
    [$j, $c] = jdiff(report(), $head);
    check($c === 0 && $j['regressions'] === ['wall_ns', 'sql_ops'], 'regression without flag exits 0 yet lists metrics');
    check(abs(metric($j, 'totals', 'wall_ns')['pct'] - 20) < 1e-9 && abs(metric($j, 'totals', 'sql_ops')['pct'] - 30) < 1e-9, 'regression pct');
    [, $c] = jdiff(report(), $head, ['--fail-on-regression']);
    check($c === 1, 'regression with flag exits 1');
    // Outside work compares only when both runs measured it.
    $outside = static fn(int $ns): array => report() + ['outside' => ['wall_ns' => $ns]];
    [$j] = jdiff($outside(5 * $ms), $outside(2 * $ms));
    check(metric($j, 'totals', 'outside_ns')['delta'] === -3 * $ms, 'outside delta');
    [$j] = jdiff(report(), $outside(2 * $ms));
    check(!isset($j['totals']['outside_ns']), 'outside needs both reports');
    [$c, $o, $e] = dawdle(['--fail-on-regression', write('base.json', report()), write('head.json', $head)]);
    check($c === 1 && $o !== '' && $o[0] !== '{' && stripos($o . $e, 'regress') !== false && stripos($o, 'wall') !== false, 'human regression');
    [$c, $o] = dawdle([write('base.json', report()), write('head.json', $head)]);
    check($c === 0 && $o !== '' && $o[0] !== '{', 'human output without gate');
    check(verdict(1_000_000_000, 1_000_000_000, 100, 100, ['--fail-on-regression']) === [], 'no change');
    check(verdict(100 * $ms, 160 * $ms, 100, 100) === [], 'noise: big pct, small wall delta');
    check(verdict(10_000_000_000, 10_500_000_000, 100, 100) === [], 'noise: big delta, small wall pct');
    check(verdict(1_000_000_000, 1_000_000_000, 100, 115) === [], 'noise: big pct, small sql delta');
    check(verdict(1_000_000_000, 1_000_000_000, 1000, 1050) === [], 'noise: big sql delta, small pct');
    check(verdict(1_000_000_000, 1_300_000_000, 100, 100) === ['wall_ns'], 'wall alone');
    check(verdict(1_000_000_000, 1_000_000_000, 100, 140) === ['sql_ops'], 'sql alone');

    // Boundaries: pct is strictly above, minimum delta is inclusive.
    check(verdict(1_000_000_000, 1_150_000_000, 1, 1) === [], 'wall exactly 15%');
    check(verdict(1_000_000_000, 1_150_000_001, 1, 1) === ['wall_ns'], 'wall just above 15%');
    check(verdict(500 * $ms, 600 * $ms, 1, 1) === ['wall_ns'], 'wall delta exactly 100ms');
    check(verdict(500 * $ms, 600 * $ms - 1, 1, 1) === [], 'wall delta just below 100ms');
    check(verdict(1, 1, 200, 220) === [], 'sql exactly 10%');
    check(verdict(1, 1, 200, 221) === ['sql_ops'], 'sql just above 10%');
    check(verdict(1, 1, 20, 40) === ['sql_ops'], 'sql delta exactly 20');
    check(verdict(1, 1, 20, 39) === [], 'sql delta 19');

    // Zero baseline: percentage is null and only the minimum delta decides.
    check(verdict(0, 100 * $ms, 0, 20) === ['wall_ns', 'sql_ops'], 'zero base at minimum');
    check(verdict(0, 100 * $ms - 1, 0, 19) === [], 'zero base below minimum');
    check(verdict(0, 100 * $ms, 0, 20, ['--min-wall-delta-ms', '200', '--min-sql-delta', '30']) === [], 'zero base custom minimum');
    [$j] = jdiff(report(['wall_ns' => 0, 'sql_ops' => 0]), report(['wall_ns' => 5 * $ms, 'sql_ops' => 3]));
    check(metric($j, 'totals', 'wall_ns')['pct'] === null && metric($j, 'totals', 'sql_ops')['pct'] === null, 'zero base pct null');
    [$j] = jdiff(report(['wall_ns' => 0, 'sql_ops' => 0]), report(['wall_ns' => 0, 'sql_ops' => 0]));
    check(metric($j, 'totals', 'sql_ops')['pct'] === null && $j['regressions'] === [], 'zero to zero');

    // Custom options, split and equals forms.
    check(verdict(1_000_000_000, 1_200_000_000, 100, 130, ['--max-wall-pct', '25', '--max-sql-pct=40']) === [], 'looser pct');
    check(verdict(1_000_000_000, 1_200_000_000, 100, 130, ['--min-wall-delta-ms=300', '--min-sql-delta', '50']) === [], 'larger minimums');
    check(verdict(1_000_000_000, 1_100_000_000, 100, 108, ['--max-wall-pct', '5', '--max-sql-pct', '5', '--min-wall-delta-ms', '1', '--min-sql-delta', '1']) === ['wall_ns', 'sql_ops'], 'stricter');
    check(verdict(1_000_000_000, 1_100_000_000, 100, 108, ['--max-wall-pct=10', '--max-sql-pct=8', '--min-wall-delta-ms=1', '--min-sql-delta=1']) === [], 'custom equality is not a regression');
    check(verdict(1_000_000_000, 1_000_000_001, 100, 101, ['--max-wall-pct', '0', '--max-sql-pct', '0', '--min-wall-delta-ms', '0', '--min-sql-delta', '0']) === ['wall_ns', 'sql_ops'], 'zero thresholds');
    check(verdict(1_000_000_000, 1_000_000_000, 100, 100, ['--max-wall-pct', '0', '--min-wall-delta-ms', '0']) === [], 'zero thresholds ignore equality');

    // Comparability warnings name the field, in JSON and human output.
    $cases = [
        'runner_exit' => [report([], ['runner_exit' => 0]), report([], ['runner_exit' => 1])],
        'invalid_tests' => [report(), report(['invalid_tests' => 2])],
        'clipped_tests' => [report(), report(['clipped_tests' => 1])],
        'tests' => [report(), report(['tests' => 5])],
        'PHP' => [report(), report([], ['php' => '8.4.0'])],
        'Dawdle version differs: 0.9.1 -> 0.9.2' => [report([], ['dawdle_version' => '0.9.1']), report([], ['dawdle_version' => '0.9.2'])],
        'Dawdle version differs: unknown -> 0.9.1' => [report(), report([], ['dawdle_version' => '0.9.1'])],
        'Dawdle version differs: mixed -> mixed' => [report([], ['dawdle_version' => 'mixed']), report([], ['dawdle_version' => 'mixed'])],
        'min_ms' => [report(), report([], ['min_ms' => 0])],
        'Database drivers' => [report([], ['database_drivers' => ['sqlite']]), report([], ['database_drivers' => ['mysql']])],
    ];
    foreach ($cases as $field => [$bb, $hh]) {
        [$j, $c] = jdiff($bb, $hh, ['--fail-on-regression']);
        $hit = array_filter($j['warnings'], static fn($w) => is_string($w) && str_contains($w, $field));
        check($c === 0 && count($hit) >= 1 && $j['regressions'] === [], "JSON warning $field");
        [$c, $o, $e] = dawdle([write('b.json', $bb), write('h.json', $hh)]);
        check($c === 0 && str_contains($o . $e, $field), "human warning $field");
    }
    [$j] = jdiff(report(), report(['tests' => 5, 'invalid_tests' => 1, 'clipped_tests' => 1], ['runner_exit' => 3]));
    check(count($j['warnings']) >= 4, 'multiple warnings');
    [$c, $o, $e] = dawdle([write('b.json', report()), write('h.json', report())]);
    check($c === 0 && stripos($o . $e, 'warning') === false, 'no warning noise when comparable');

    [$j] = jdiff(report([], ['runner_exit' => 1]), report([], ['runner_exit' => 1]));
    check(str_contains(implode(' ', $j['warnings']), 'runner_exit'), 'same nonzero exit still warns');

    // Layers and files: union of keys; absent side counts as zero.
    $base = report(['layers_ns' => ['body' => 700_000_000, 'pdo' => 300_000_000]], [], [
        'tests/A.php' => fileMetrics(600 * $ms, 60), 'tests/Gone.php' => fileMetrics(400 * $ms, 40),
    ]);
    $head = report(['wall_ns' => 1_100_000_000, 'layers_ns' => ['body' => 700_000_000, 'sleep' => 400_000_000]], [], [
        'tests/A.php' => fileMetrics(700 * $ms, 90), 'tests/New.php' => fileMetrics(400 * $ms, 10),
    ]);
    [$j] = jdiff($base, $head);
    $m = metric($j, 'layers_ns', 'pdo');
    check($m['base'] === 300_000_000 && $m['head'] === 0 && $m['delta'] === -300_000_000 && abs($m['pct'] + 100) < 1e-9, 'layer removed');
    $m = metric($j, 'layers_ns', 'sleep');
    check($m['base'] === 0 && $m['head'] === 400_000_000 && $m['pct'] === null, 'layer added');
    check(metric($j, 'layers_ns', 'body')['delta'] === 0, 'layer matched');
    check($j['files']['tests/Gone.php']['status'] === 'removed' && metric($j['files']['tests/Gone.php'], 'wall_ns')['head'] === 0
        && metric($j['files']['tests/Gone.php'], 'sql_ops')['base'] === 40, 'file removed');
    check($j['files']['tests/New.php']['status'] === 'added' && metric($j['files']['tests/New.php'], 'wall_ns')['base'] === 0
        && metric($j['files']['tests/New.php'], 'wall_ns')['pct'] === null, 'file added');
    $m = metric($j['files']['tests/A.php'], 'sql_ops');
    check($j['files']['tests/A.php']['status'] === 'matched' && $m['delta'] === 30 && abs($m['pct'] - 50) < 1e-9, 'file matched');
    check(metric($j['files']['tests/A.php'], 'wall_ns')['delta'] === 100 * $ms, 'file wall delta');
    [$c, $o] = dawdle(['--fail-on-regression', write('b.json', $base), write('h.json', $head)]);
    check($c === 0, 'file increases alone are not gated');
    foreach (['[added]', '[removed]', 'tests/A.php', 'pdo', 'sleep', 'SQL ops increases', 'case time decreases',
        'without the profiler'] as $label) {
        check(str_contains($o, $label), "human summary missing $label");
    }

    // Findings match by kind and location; a match changes with >=10 ms and >=20% of the base.
    $c = changes(
        [at(1, 30 * $ms, 1, ['site' => 'b.php:1']), at(2, 20 * $ms, 2), at(3, 40 * $ms), at(4, 20 * $ms), at(5, 100 * $ms), at(6, 50 * $ms),
            at(7, 20 * $ms), at(8, 100 * $ms), finding('hotspot', 20 * $ms, ['layer' => 'redis', 'site' => 'a.php:9'], at(9, 20 * $ms)['examples'])],
        [at(10, 15 * $ms, 1, ['site' => 'c.php:10']), at(2, 30 * $ms, 3), at(3, 30 * $ms), at(4, 25 * $ms), at(5, 110 * $ms), at(6, 60 * $ms),
            at(7, 30 * $ms - 1), at(8, 119_999_999), finding('hotspot', 50 * $ms, ['layer' => 'mailer', 'site' => 'a.php:9'], at(9, 50 * $ms)['examples'])],
    );
    $want = ['sleep||b.php:1' => 'resolved', 'sleep||c.php:10' => 'new', 'sleep||a.php:2' => 'increased',
        'sleep||a.php:3' => 'decreased', 'sleep||a.php:6' => 'increased', 'hotspot|redis|a.php:9' => 'resolved',
        'hotspot|mailer|a.php:9' => 'new'];
    check(count($c) === count($want), 'finding set: ' . implode(',', array_keys($c)));
    foreach ($want as $k => $status) {
        check($c[$k]['status'] === $status, "finding $k");
    }
    $m = $c['sleep||c.php:10']['exposed_ns'];
    check($m['base'] === 0 && $m['head'] === 15 * $ms && $m['delta'] === 15 * $ms && $m['pct'] === null, 'new finding metric');
    $m = $c['sleep||b.php:1']['exposed_ns'];
    check($m['head'] === 0 && $m['delta'] === -30 * $ms && abs($m['pct'] + 100) < 1e-9, 'resolved finding metric');
    $m = $c['sleep||a.php:2'];
    check($m['exposed_ns']['delta'] === 10 * $ms && abs($m['exposed_ns']['pct'] - 50) < 1e-9
        && $m['cases'] === ['base' => 2, 'head' => 3, 'delta' => 1, 'pct' => 50], 'increased finding metric (10 ms inclusive)');
    check($c['sleep||a.php:3']['exposed_ns']['delta'] === -10 * $ms, 'decreased finding metric');
    check($m['kind'] === 'sleep' && $m['pattern'] === 'fixed' && !isset($m['examples'], $m['advice']), 'finding identity fields');
    // Editing a file moves its lines: the same cost elsewhere in it is neither fixed nor new.
    $moved = changes([at(1, 50 * $ms, 2)], [at(4, 52 * $ms, 3)]);
    $m = $moved['sleep||a.php:4'] ?? [];
    check(count($moved) === 1 && $m['status'] === 'probably_moved' && $m['sites'] === ['base' => ['a.php:1' => 50 * $ms], 'head' => ['a.php:4' => 52 * $ms]]
        && $m['exposed_ns']['delta'] === 2 * $ms && $m['cases']['delta'] === 1, 'a moved line');
    check(changes([at(1, 50 * $ms)], [at(4, 10 * $ms)])['sleep||a.php:4']['status'] === 'decreased', 'moved and cheaper');
    // Every line of one report in the other: each compares with itself, so a fixed or a new site beside others shows.
    $c = changes([at(1, 50 * $ms), at(9, 50 * $ms)], [at(9, 50 * $ms)]);
    check(array_map(static fn(array $f): string => $f['status'], $c) === ['sleep||a.php:1' => 'resolved'], 'one site fixed, the other in place');
    $c = changes([at(9, 50 * $ms)], [at(1, 50 * $ms), at(9, 50 * $ms)]);
    check(array_map(static fn(array $f): string => $f['status'], $c) === ['sleep||a.php:1' => 'new'], 'one site added, the other in place');
    // Two sites shifted onto each other's lines: line 20 is not the site that was at line 20, so neither is named alone.
    $c = changes([at(10, 90 * $ms), at(20, 30 * $ms)], [at(20, 90 * $ms), at(30, 30 * $ms)]);
    $m = $c['sleep||{"base":["a.php:10","a.php:20"],"head":["a.php:20","a.php:30"]}'] ?? [];
    check(count($c) === 1 && $m['status'] === 'probably_moved' && !isset($m['site']) && !isset($m['cases']) && $m['exposed_ns']['delta'] === 0, 'lines that cannot be paired');
    $c = changes([at(10, 90 * $ms), at(20, 30 * $ms)], [at(25, 30 * $ms)]);
    check(count($c) === 1 && reset($c)['status'] === 'unclear' && !isset(reset($c)['cases']) && reset($c)['exposed_ns']['delta'] === -90 * $ms, 'a fix that moves the other site');
    // Whatever the pairs, something changed: other sites of the file must not dilute it, nor smaller changes come before it.
    $noise = array_map(static fn(int $i): array => at(1, 11 * $ms, 1, ['site' => "n$i.php:1"]), range(1, 5));
    foreach ([[[20 => 10_000], [10 => 1500, 21 => 10_000], 1500, 1500], [[10 => 1500, 20 => 10_000], [19 => 10_000], -1500, 1500],
        [[10 => 1000, 20 => 10_000], [10 => 2000, 21 => 10_000], 1000, 1000], [[10 => 1000, 20 => 10_000], [11 => 5000, 21 => 6000], 0, 8000]] as [$was, $is, $delta, $least]) {
        $sites = static fn(array $costs): array => array_map(static fn(int $line, int $cost): array => at($line, $cost * $ms), array_keys($costs), $costs);
        $first = array_values(changes($sites($was), [...$noise, ...$sites($is)]))[0];
        check($first['status'] === 'unclear' && $first['exposed_ns']['delta'] === $delta * $ms && $first['least_change_ns'] === $least * $ms
            && isset($first['sites']) && !isset($first['site']) && !isset($first['cases']), "unclear change of $least ms");
    }
    [$rc, $o] = dawdle(array_map(static fn(array $x): string => write($x[0], report(['tests' => 10], ['slowest' => []], ['a.php' => fileMetrics(1_000_000_000, 100, 10)], $x[1])),
        [['b.json', $sites($was)], ['h.json', $sites($is)]]));
    check($rc === 0 && str_contains($o, "unclear sleep (fixed)  0 ms, at least 8000.000 ms changed  a.php (2 sites -> 2, unclear which is which)\n"), 'changes that cancel out');
    // One test in two sites is one case: the sum of both is not a number of cases.
    $c = changes([at(10, 30 * $ms), at(20, 30 * $ms)], [at(11, 30 * $ms), at(21, 30 * $ms)]);
    check(count($c) === 1 && reset($c)['status'] === 'probably_moved' && !isset(reset($c)['cases']), 'cases only when exact');
    $c = changes([at(1, 50 * $ms)], [at(1, 50 * $ms, 1, ['site' => 'moved.php:1'])]);
    check(count($c) === 2, 'another file is another place');
    // Moves come after the changes, whatever their time.
    $side = static fn(string $name, array $findings): string => write($name, report([], ['slowest' => []], ['a.php' => fileMetrics(1_000_000_000, 100, 4)], $findings));
    $polling = static fn(int $line): array => at($line, 90 * $ms, 1, ['pattern' => 'polling']);
    $sides = [$side('b.json', [at(1, 900 * $ms), $polling(10), $polling(20)]), $side('h.json', [at(4, 800 * $ms), $polling(12)])];
    [$rc, $o] = dawdle(['--out', "$dir/moves.json", ...$sides]);
    check($rc === 0 && array_column(json_decode(file_get_contents("$dir/moves.json"), true)['findings'], 'status') === ['unclear', 'probably_moved']
        && str_contains($o, "probably moved sleep (fixed)  -100.000 ms (-11.1%), cases 1 -> 1  a.php:4 (probably was line 1)\n")
        && str_contains($o, "unclear sleep (polling)  -90.000 ms (-50.0%)  a.php (2 sites -> 1, unclear which is which)\n"), 'human moves');
    // Whole suites are compared, not top lists: many unchanged sites in a new order are no change.
    $many = array_map(static fn(int $line): array => at($line, (20 + $line) * $ms), range(1, 12));
    check(changes($many, array_reverse($many)) === [], 'no truncation artefact');
    $packages = changes([at(1, 20 * $ms, 1, ['packages' => ['acme/a']])], [at(1, 20 * $ms, 1, ['packages' => ['acme/b']])]);
    check($packages['sleep||a.php:1acme/a']['status'] === 'resolved' && $packages['sleep||a.php:1acme/b']['status'] === 'new',
        'packages are part of the location');
    [$j, $c] = jdiff(report(), report([], [], null, [finding('sleep', 900 * $ms, ['pattern' => 'fixed']), finding('gc_thrashing', 50 * $ms)]), ['--fail-on-regression']);
    check($c === 0 && $j['regressions'] === [] && count($j['findings']) === 3, 'findings are not gated and kinds stay separate');
    [$c, $o] = dawdle([write('b.json', report()), write('h.json', report([], [], null, [finding('sleep', 40 * $ms, ['pattern' => 'fixed', 'site' => 'a.php:3'])]))]);
    check(str_contains($o, 'Finding changes') && str_contains($o, 'new sleep (fixed)  +40.000 ms (n/a), cases 0 -> 1  a.php:3')
        && str_contains($o, 'resolved sleep (fixed)  -20.000 ms'), 'human finding changes');
    [$j] = jdiff(report([], [], null, []), report([], [], null, []));
    check($j['findings'] === [], 'empty findings');
    // A layer hotspot is no location: layers_ns already compares the layer.
    $hotspot = ['kind' => 'hotspot', 'layer' => 'setup', 'exposed_ns' => 300 * $ms, 'files' => 1, 'framework' => 'generic',
        'advice' => 'No specific cause found.', 'top_files' => [['file' => 'a.php', 'layer_ns' => 300 * $ms, 'tests' => 1]]];
    check(changes([], [$hotspot]) === [] && changes([$hotspot], []) === [], 'layer hotspots are not finding changes');
    check(array_keys(changes([$hotspot], [$hotspot, at(1, 20 * $ms)])) === ['sleep||a.php:1'], 'located findings still compare beside a hotspot');
    // A data set is identified by its method, whatever its row count: fewer rows are a change, not a new finding.
    $churn = static fn(int $ns, int $cases): array => ['cases' => $cases, 'wall_ns' => 2 * $ns] + finding('dataset_churn', $ns, ['site' => 'a.php::testRows'],
        [['file' => 'a.php', 'method' => 'testRows', 'case_index' => 1, 'exposed_ns' => $ns]]);
    $moved = changes([$churn(80 * $ms, 20)], [$churn(40 * $ms, 10)]);
    check(array_keys($moved) === ['dataset_churn||a.php::testRows'] && $moved['dataset_churn||a.php::testRows']['status'] === 'decreased' && $moved['dataset_churn||a.php::testRows']['cases']['delta'] === -10
        && $moved['dataset_churn||a.php::testRows']['exposed_ns']['delta'] === -40 * $ms, 'a data set matches by its method');
    check(array_column(changes([], [$churn(40 * $ms, 10)]), 'status') === ['new'], 'a new data set');
    // Fields that advice and summaries read must be there.
    $noPattern = finding('sleep', 20 * $ms, ['site' => 'a.php:1']);
    $noExamples = finding('sleep', 20 * $ms, ['pattern' => 'fixed', 'site' => 'a.php:1'], []);
    $listPattern = finding('sleep', 20 * $ms, ['pattern' => ['fixed'], 'site' => 'a.php:1']);
    $listFactory = finding('factory_cascade', 20 * $ms, ['factory' => ['A']]);
    $textPeak = finding('repeated_reads', 20 * $ms, ['scope' => 'body', 'peak_select_count' => '12']);
    foreach (['without pattern' => $noPattern, 'without examples' => $noExamples, 'with a list pattern' => $listPattern,
        'with a list factory' => $listFactory, 'with a text peak' => $textPeak] as $name => $bad) {
        foreach ([[report(), report([], [], null, [$bad])], [report([], [], null, [$bad]), report()]] as [$base, $head]) {
            [$c, $o, $e] = dawdle([write('b.json', $base), write('h.json', $head)]);
            check($c === 2 && $o === '' && str_contains($e, 'Invalid'), "finding $name is invalid");
        }
    }

    // Unknown additive fields are tolerated; all-excluded reports are valid.
    $extra = with(with(report(['lazy_loading_calls' => 3]), ['new_top'], ['x' => 1]), ['findings', 1], finding('brand_new_kind', 20 * $ms,
        ['new_location' => 'x']) + ['new_count' => 2]);
    [$j, $c] = jdiff(report(), $extra);
    check($c === 0 && $j['schema'] === 'dawdle-diff/2', 'additive fields');
    $empty = report([], ['excluded' => [['case_index' => 1, 'file' => 'tests/A.php', 'method' => 'testA', 'reason' => 'fiber']], 'slowest' => []]);
    $empty['files'] = new stdClass();
    $empty['findings'] = [];
    $empty['totals'] = ['tests' => 0, 'invalid_tests' => 1, 'clipped_tests' => 0, 'wall_ns' => 0, 'layers_ns' => new stdClass()];
    $emptyJson = json_encode($empty);
    [$j, $c] = jdiff($emptyJson, report(), ['--fail-on-regression']);
    check($c === 1 && $j['regressions'] === ['wall_ns', 'sql_ops'], 'all-excluded base accepted');
    check(metric($j, 'totals', 'sql_ops')['base'] === 0 && metric($j, 'totals', 'wall_ns')['base'] === 0, 'all-excluded base metrics are zero');
    check(count(array_filter($j['warnings'], static fn($w) => str_contains($w, 'invalid_tests'))) >= 1, 'all-excluded warns');
    // The note says what was measured when case time and CPU change in different ways. [case time, PHP CPU, child CPU] in ms.
    $ms = 1_000_000;
    foreach ([
        'alike' => [[1000, 500, 0], [1030, 510, 0], null], 'both more' => [[1000, 500, 0], [1200, 650, 0], null], 'both less' => [[1000, 500, 0], [600, 200, 0], null],
        'children explain the time' => [[1000, 100, 600], [1400, 100, 1000], null], 'too short' => [[100, 10, 0], [199, 10, 0], null],
        'too small a change' => [[11750, 5520, 0], [11760, 5150, 0], null],
        'less CPU, more time' => [[1000, 600, 0], [1030, 420, 0], ['3.0% more', '30.0% less']],
        'less time, same CPU' => [[1400, 800, 0], [1000, 800, 0], ['28.6% less', 'the same']],
        'same time, more CPU' => [[1000, 500, 0], [1000, 700, 0], ['the same', '40.0% more']],
        'ten times the CPU' => [[1000, 10, 0], [1500, 100, 0], ['50.0% more', '900.0% more']],
        'work moved out of a child' => [[1000, 800, 600], [1400, 800, 0], ['40.0% more', '42.9% less']],
        'children compute while the test waits' => [[410, 19, 26], [589, 19, 657], ['43.7% more', '1402.2% more']],
        'no CPU' => [[1000, 0, 0], [1500, 0, 0], ['50.0% more', 'the same']],
        'CPU from zero' => [[1000, 0, 0], [1000, 500, 0], ['the same', '500 ms more']],
        'time from zero' => [[0, 0, 0], [500, 0, 0], ['500 ms more', 'the same']],
    ] as $name => [$was, $is, $sizes]) {
        [$j, $c] = jdiff(cpuReport(...array_map(static fn(int $n): int => $n * $ms, $was)), cpuReport(...array_map(static fn(int $n): int => $n * $ms, $is)), ['--fail-on-regression']);
        $note = $j['cpu_note'] ?? null;
        check($sizes === null ? $note === null : str_starts_with((string) $note, "Tests took $sizes[0] time and used $sizes[1] CPU (PHP + children). Besides the code,"), "CPU note: $name: $note");
        check(!preg_match('~work|waited|regression|improvement~', (string) $note), "the note only says what was measured: $name");
        check($j['regressions'] === ($is[0] - $was[0] >= 100 && $is[0] > 1.15 * $was[0] ? ['wall_ns'] : []) && $c === (int) ($j['regressions'] !== []), "CPU decides no regression: $name");
        foreach (['cpu_ns' => 1, 'child_cpu_ns' => 2] as $key => $i) {
            check(metric($j, 'totals', $key)['delta'] === ($is[$i] - $was[$i]) * $ms && metric($j, 'files', 'tests/A.php', $key) === $j['totals'][$key], "CPU compared: $name");
        }
    }
    // Half the tests ran: the note asks for the same ones, as the warning does.
    $half = cpuReport(1000 * $ms, 400 * $ms);
    $half['totals']['tests'] = $half['files']['tests/A.php']['tests'] = 2;
    [$j] = jdiff(cpuReport(1000 * $ms, 800 * $ms), $half);
    check(str_contains($j['warnings'][0], 'different valid case counts') && str_ends_with($j['cpu_note'], 'repeat both runs with the same tests and machine load.'), 'fewer tests');
    [, $o] = dawdle([write('b.json', cpuReport(1000 * $ms, 800 * $ms)), write('h.json', cpuReport(1400 * $ms, 600 * $ms))]);
    check(preg_match('~  PHP CPU +800\.000 ms -> +600\.000 ms  -200\.000 ms \(-25\.0%\)\n.*^Tests took 40\.0% more time .*\nRegression thresholds exceeded: wall_ns \(they do not look at CPU\)\n~ms', $o) === 1
        && str_contains($o, "tests/A.php  CPU (PHP + children) -200.000 ms (-25.0%)\n") && !str_contains($o, 'Child CPU'), "human CPU: $o");
    // A report without CPU says nothing about it: absent is not zero.
    foreach ([[report(), cpuReport($ms, $ms), ['CPU time is only in the head report, so it is not compared.']],
        [cpuReport($ms, $ms), report(), ['CPU time is only in the base report, so it is not compared.']], [report(), report(), []]] as [$was, $is, $warnings]) {
        [$j] = jdiff($was, $is);
        check($j['warnings'] === $warnings && !isset($j['totals']['cpu_ns']) && !isset($j['files']['tests/A.php']['cpu_ns']) && !isset($j['cpu_note']),
            'CPU not measured');
    }

    [$j, $c] = jdiff(report(), $emptyJson);
    check($c === 0 && metric($j, 'totals', 'sql_ops')['head'] === 0 && $j['files']['tests/A.php']['status'] === 'removed', 'all-excluded head');
    [$j, $c] = jdiff($emptyJson, $emptyJson, ['--fail-on-regression']);
    check($c === 0 && $j['regressions'] === [], 'both all-excluded');

    // Invalid input: exit 2, nothing on stdout, a diagnostic on stderr, never a partial result.
    $bad = ['not json' => '{nope', 'empty file' => '', 'trailing garbage' => json_encode(report()) . ' x',
        'array root' => '[]', 'scalar root' => '1', 'null root' => 'null'];
    $bad['excluded with findings'] = with($empty, ['findings'], report()['findings']);
    $bad['too many examples'] = with(report(), ['findings', 0, 'examples'], array_map(static fn(int $i): array =>
        ['file' => 'tests/A.php', 'method' => 'testA', 'case_index' => $i, 'exposed_ns' => 1], [1, 2, 3, 4]));
    $bad['hotspot of an unknown file'] = with(report(), ['findings', 0], ['kind' => 'hotspot', 'layer' => 'other', 'exposed_ns' => 5,
        'files' => 1, 'framework' => 'generic', 'top_files' => [['file' => 'absent.php', 'layer_ns' => 5, 'tests' => 1]]]);
    foreach (['totals:cpu_ns' => [null, -1, 5], 'totals:child_cpu_ns' => ['5', 5], 'files:tests/A.php:cpu_ns' => [null, 1.5, 7],
        'slowest:0:cpu_ns' => [null, -1]] as $field => $values) {
        foreach ($values as $i => $value) {
            $bad["$field #$i"] = with(cpuReport(1_000_000_000, 10), explode(':', $field), $value);
        }
    }
    $bad['CPU without child processes'] = cpuReport(1_000_000_000, 10);
    unset($bad['CPU without child processes']['totals']['child_cpu_ns']);
    foreach ([
        'scope' => [false, null], 'excluded' => [42, [[]]], 'slowest' => ['bad', [[]]],
        'slowest:0:wall_ns' => [-1], 'slowest:0:case_index' => [0, 5],
        'schema' => [null, 1, 'dawdle/1'], 'php' => [null, 8, ''], 'dawdle_version' => [1], 'frameworks' => [null, 'laravel'],
        'database_drivers' => [null, 'mysql', [1], ['My SQL'], [''], ['a' => 'mysql']], 'workers' => [0, '2', -1],
        'totals:excluded_by_reason' => [['fiber' => 1], ['fiber' => 0], [1], 'fiber'],
        'partial' => [true, null], 'incomplete_processes' => [1, -1, null],
        'runner_ns' => ['x', -5], 'runner_exit' => ['0', 0.5], 'min_ms' => ['10', -1],
        'totals' => [null, [1]], 'totals:wall_ns' => ['5', 1.5, -1, true, null],
        'totals:tests' => ['4', 3], 'totals:invalid_tests' => [-1], 'totals:clipped_tests' => [0.5, 5],
        'totals:sql_ops' => [-1, 200], 'totals:sleeps' => ['x'], 'totals:gc_calls' => [null],
        'totals:layers_ns' => [5, []], 'totals:layers_ns:body' => ['x', -1, 1.5, 42],
        'files' => [3, [fileMetrics(1, 1)]], 'files:tests/A.php' => [3],
        'files:tests/A.php:wall_ns' => [null, '1', -1], 'files:tests/A.php:sql_ops' => [null, 1.5],
        'files:tests/A.php:tests' => ['x', -2], 'findings' => ['x', null, ['a' => finding('sleep', 1)]], 'findings:0' => ['x'],
        'findings:0:kind' => [null, 1], 'findings:0:framework' => [null, 1], 'findings:0:exposed_ns' => [null, '5', -5, 1.5, 0],
        'findings:0:cases' => [null, -1], 'findings:0:files' => [null, '1'], 'findings:0:site' => [1, [], [1]],
        'findings:0:examples' => [null, 'x'], 'findings:0:examples:0:file' => [null, 1, 'absent.php'],
        'findings:0:examples:0:method' => [null, 1], 'findings:0:examples:0:case_index' => [null, 0, '1', 5],
        'findings:0:examples:0:exposed_ns' => [null, '5', -5, 1.5],
    ] as $field => $values) {
        $path = explode(':', $field);
        foreach ($values as $i => $value) {
            $bad["$field #$i"] = with(report(), $path, $value);
        }
    }
    foreach ($bad as $name => $doc) {
        foreach (['base', 'head'] as $side) {
            $b = $side === 'base' ? $doc : report();
            $h = $side === 'head' ? $doc : report();
            [$c, $o, $e] = dawdle(['--format=json', '--fail-on-regression', '--out', "$dir/partial.json",
                write('b.json', $b), write('h.json', $h)]);
            check($c === 2 && $o === '' && $e !== '' && !file_exists("$dir/partial.json"), "Invalid $name ($side) -> $c");
        }
    }
    [$c, $o, $e] = dawdle([write('b.json', '{nope'), write('h.json', report())]);
    check($c === 2 && $o === '' && $e !== '', 'human invalid input');
    [$c, $o, $e] = dawdle([write('b.json', report()), "$dir/absent.json"]);
    check($c === 2 && $o === '' && $e !== '', 'missing file');
    [$c, $o, $e] = dawdle([write('b.json', report()), $dir]);
    check($c === 2 && $o === '' && $e !== '', 'directory as input');

    [$c] = dawdle(['file://' . $dir . '/b.json', 'b.json']);
    check($c === 2, 'reject stream wrappers');

    [$scopes] = jdiff(report(), report([], ['scope' => 'combined shards']));
    check(str_contains(implode(' ', $scopes['warnings']), 'scopes differ'), 'scope changes');
    [$workers] = jdiff(report([], ['workers' => 2]), report([], ['workers' => 3]));
    check(str_contains(implode(' ', $workers['warnings']), 'observed test processes'), 'worker changes');
    // A report from before 0.6.0 names no drivers: nothing to compare, nothing to warn about.
    [$older] = jdiff(report(), report([], ['database_drivers' => ['mysql']]));
    [$same] = jdiff(report([], ['database_drivers' => ['mysqli', 'sqlite']]), report([], ['database_drivers' => ['mysqli', 'sqlite']]));
    check($older['warnings'] === [] && $same['warnings'] === [], 'drivers compared only when both reports name them');

    // --out and paths.
    $bf = write('base.json', report());
    $hf = write('head.json', report(['wall_ns' => 1_300_000_000]));
    [$c, $o] = dawdle(['--out', 'human.json', $bf, $hf]);
    check($c === 0 && str_contains($o, 'Dawdle diff') && json_decode(file_get_contents("$dir/human.json"))->schema === 'dawdle-diff/2', 'human with --out');
    [$c, $o] = dawdle(['--format=json', '--out', "$dir/res ult.json", $bf, $hf]);
    check($c === 0 && $o === file_get_contents("$dir/res ult.json") && json_decode($o, true)['schema'] === 'dawdle-diff/2', '--out equals stdout');
    $before = file_get_contents("$dir/res ult.json");
    [$c, $o, $e] = dawdle(['--format=json', '--out', "$dir/res ult.json", $hf, $bf]);
    check($c === 2 && $e !== '' && file_get_contents("$dir/res ult.json") === $before, 'existing --out is kept');
    [$c] = dawdle(['--format=json', "--out=$dir/eq.json", $bf, $hf]);
    check($c === 0 && is_file("$dir/eq.json") && (fileperms("$dir/eq.json") & 0777) === (0666 & ~umask()), '--out=path under caller umask');
    [$c, $o, $e] = dawdle(['--format=json', '--out', "$dir/no-such-dir/r.json", $bf, $hf]);
    check($c === 2 && $e !== '', 'missing --out directory');
    $hash = hash_file('sha256', $bf);
    foreach ([$bf, $hf] as $input) {
        [$c] = dawdle(['--format=json', '--out', $input, $bf, $hf]);
        check($c === 2 && hash_file('sha256', $bf) === $hash, 'input is never overwritten');
    }
    [$c, $o] = dawdle(['--format=json', '--fail-on-regression', '--out', "$dir/gate.json", $bf, $hf]);
    check($c === 1 && $o === file_get_contents("$dir/gate.json") && json_decode($o, true)['regressions'] === ['wall_ns'], '--out written even on regression');
    // Relative paths, spaces and a dash-leading name after --.
    mkdir("$dir/sub dir");
    file_put_contents("$dir/sub dir/-base.json", json_encode(report()));
    file_put_contents("$dir/sub dir/head 1.json", json_encode(report()));
    [$c, $o] = dawdle(['--format=json', '--', '-base.json', 'head 1.json'], [], "$dir/sub dir");
    check($c === 0 && json_decode($o, true)['regressions'] === [], 'relative and odd names');
    [$c, $o] = dawdle(['--format=json', '--', "$dir/sub dir/-base.json", "$dir/sub dir/-base.json"]);
    check($c === 0 && json_decode($o, true)['warnings'] === [], 'same file twice');
    check(!file_exists("$dir/cache") && !file_exists("$dir/missing"), 'no build side effects');
    echo "OK: dawdle diff acceptance\n";
    $rc = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    $rc = 1;
} finally {
    rmtree($dir);
}
exit($rc);
