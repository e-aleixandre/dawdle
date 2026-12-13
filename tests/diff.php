<?php
declare(strict_types=1);

// Offline acceptance tests for `bin/dawdle diff`. Run with `php -n tests/diff.php`.
// Every invocation goes through the real launcher with all build inputs pointing
// at missing paths, so the command must not compile, probe or load the extension.

$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/dawdle-diff-' . bin2hex(random_bytes(6));
if (!mkdir($dir, 0700)) {
    fwrite(STDERR, "Cannot create $dir\n");
    exit(2);
}

function rmtree(string $p): void
{
    if (is_dir($p) && !is_link($p)) {
        foreach (scandir($p) as $e) {
            if ($e !== '.' && $e !== '..') {
                rmtree("$p/$e");
            }
        }
        rmdir($p);
    } elseif (file_exists($p) || is_link($p)) {
        unlink($p);
    }
}

function check(bool $c, string $m): void
{
    if (!$c) {
        throw new RuntimeException($m);
    }
}

/** @return array{int,string,string} */
function dawdle(array $args, array $env = [], ?string $cwd = null): array
{
    global $root, $dir;
    $missing = "$dir/missing";
    $env += [
        'PHP_BINARY' => PHP_BINARY, 'CC' => "$missing/cc", 'PHP_CONFIG' => "$missing/php-config",
        'DAWDLE_SO' => "$missing/dawdle.so", 'TMPDIR' => "$missing/tmp", 'XDG_CACHE_HOME' => "$dir/cache",
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $dir,
    ];
    $p = proc_open([$root . '/bin/dawdle', 'diff', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? $dir, $env);
    check(is_resource($p), 'proc_open failed');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
}

function fileMetrics(int $wall, int $sql, int $tests = 2): array
{
    return ['tests' => $tests, 'wall_ns' => $wall, 'sql_ops' => $sql];
}

function sig(string $file, string $method, int $ns, int $case = 1): array
{
    return ['file' => $file, 'method' => $method, 'case_index' => $case, 'exposed_ns' => $ns];
}

/** A valid dawdle/1 report; $totals and $top override defaults. */
function report(array $totals = [], array $top = [], ?array $files = null, ?array $signals = null): array
{
    $totals += [
        'tests' => 4, 'invalid_tests' => 0, 'wall_ns' => 1_000_000_000, 'clipped_tests' => 0,
        'sql_ops' => 100, 'factory_sql_ops' => 10, 'sleeps' => 2, 'gc_calls' => 3, 'kernel_inits' => 1,
        'layers_ns' => ['body' => $totals['wall_ns'] ?? 1_000_000_000],
    ];
    return $top + [
        'schema' => 'dawdle/1', 'php' => '8.3.6', 'runner_exit' => 0, 'runner_ns' => 2_000_000_000,
        'min_ms' => 10.0, 'scope' => 'TestCase::run in the serial runner process',
        'totals' => $totals, 'excluded' => [],
        'slowest' => [['file' => 'tests/A.php', 'method' => 'testA', 'case_index' => 1, 'wall_ns' => 500_000_000]],
        'files' => $files ?? ['tests/A.php' => fileMetrics($totals['wall_ns'], $totals['sql_ops'], $totals['tests'])],
        'signals' => $signals === [] ? new stdClass() : ($signals ?? ['sleep' => [sig('tests/A.php', 'testA', 20_000_000)]]),
    ];
}

function with(array $r, array $path, mixed $v): array
{
    $ref = &$r;
    foreach ($path as $k) {
        $ref = &$ref[$k];
    }
    $ref = $v;
    return $r;
}

function write(string $name, array|string $doc): string
{
    global $dir;
    $f = "$dir/$name";
    file_put_contents($f, is_string($doc) ? $doc : json_encode($doc, JSON_THROW_ON_ERROR));
    return $f;
}

/** Diff two documents as JSON; returns the decoded result and exit status. */
function jdiff(array|string $base, array|string $head, array $args = []): array
{
    [$code, $out, $err] = dawdle([...$args, '--format=json', write('base.json', $base), write('head.json', $head)]);
    $j = json_decode($out, true);
    check(is_array($j), "Not JSON (exit $code): $out $err");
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

function sigstatus(array $base, array $head): array
{
    $fixture = static function (array $signals): array {
        foreach ($signals['sleep'] as $i => $entry) {
            $signals['sleep'][$i]['case_index'] = $i + 1;
        }
        $signals['gc'][0]['case_index'] = 2;
        return report(['tests' => 10], ['min_ms' => 0, 'slowest' => []], ['a.php' => fileMetrics(1_000_000_000, 100, 10)], $signals);
    };
    [$j] = jdiff($fixture($base), $fixture($head));
    $r = [];
    foreach ($j['signals'] as $s) {
        $r["{$s['kind']}|{$s['file']}|{$s['method']}"] = $s;
    }
    return $r;
}

// Keep the cases and totals identical. Only the additive signal kinds are
// absent from the baseline, so even sub-millisecond exposures must appear.
function compareIntegrationReport(string $head, array $kinds): void
{
    global $dir;
    $base = json_decode(file_get_contents($head), flags: JSON_THROW_ON_ERROR);
    $expected = [];
    foreach ($kinds as $kind) {
        check(!empty($base->signals->$kind), "Missing $kind in $head");
        foreach ($base->signals->$kind as $entry) {
            $expected["$kind $entry->file::$entry->method"] = $entry->exposed_ns;
        }
        unset($base->signals->$kind);
    }
    $path = write('before.json', json_encode($base, JSON_THROW_ON_ERROR));
    $out = "$dir/" . basename($head);
    [$code, $human, $err] = dawdle(['--fail-on-regression', '--out', $out, $path, $head]);
    check($code === 0, "diff failed on $head: $err");
    $diff = json_decode(file_get_contents($out), flags: JSON_THROW_ON_ERROR);
    check($diff->schema === 'dawdle-diff/1' && !$diff->warnings && !$diff->regressions
        && count($diff->signals) === count($expected), "Unexpected changes for $head");
    foreach ($diff->signals as $index => $change) {
        $key = "$change->kind $change->file::$change->method";
        check($change->status === 'new' && $change->exposed_ns->delta === ($expected[$key] ?? null), $key);
        if ($index < 5) {
            check(str_contains($human, "new $change->kind ") && str_contains($human, "$change->file::$change->method"), $key);
        }
        unset($expected[$key]);
    }
}

$ms = 1_000_000;
try {
    if (isset($argv[1])) {
        compareIntegrationReport("$argv[1]/DoctrineReadsTest.json", ['body_repeated_reads', 'lazy_loading']);
        compareIntegrationReport("$argv[1]/LaravelReadsTest.json", ['request_repeated_reads', 'lazy_loading']);
        compareIntegrationReport("$argv[1]/FoundryCascadeTest.json", ['factory_cascade']);
        compareIntegrationReport("$argv[1]/LaravelCascadeTest.json", ['factory_cascade']);
        compareIntegrationReport("$argv[1]/InfrastructureTest.json", ['crypto_kdf', 'filesystem_scan']);
        compareIntegrationReport("$argv[1]/TransportTest.json", ['outbound_http', 'redis']);
        compareIntegrationReport("$argv[1]/SideEffectsTest.json", ['mailer', 'blade', 'bus']);
        echo "OK: diff of ORM, factory and infrastructure signals from real reports\n";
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
    check($c === 0 && $j['schema'] === 'dawdle-diff/1' && $j['warnings'] === [] && $j['regressions'] === [], 'identical');
    foreach (['wall_ns', 'runner_ns', 'sql_ops', 'factory_sql_ops', 'sleeps', 'gc_calls', 'kernel_inits'] as $k) {
        $m = metric($j, 'totals', $k);
        check($m['delta'] === 0 && ($m['pct'] === 0 || $m['pct'] === 0.0), "totals.$k");
    }
    check($j['signals'] === [], 'no signals when identical');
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
        'min_ms' => [report(), report([], ['min_ms' => 0])],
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

    // Signals: peak per kind/file/method, >=10 ms and >=20% absolute change.
    $s = sigstatus(
        ['sleep' => [sig('a.php', 'gone', 30 * $ms), sig('a.php', 'up', 20 * $ms), sig('a.php', 'down', 40 * $ms),
            sig('a.php', 'small', 20 * $ms), sig('a.php', 'lowpct', 100 * $ms), sig('a.php', 'justpct', 50 * $ms),
            sig('a.php', 'justms', 20 * $ms), sig('a.php', 'peak', 12 * $ms, 1), sig('a.php', 'peak', 40 * $ms, 2),
            sig('a.php', 'under', 100 * $ms)], 'gc' => [sig('a.php', 'up', 20 * $ms)]],
        ['sleep' => [sig('a.php', 'new', 15 * $ms), sig('a.php', 'up', 30 * $ms), sig('a.php', 'down', 30 * $ms),
            sig('a.php', 'small', 25 * $ms), sig('a.php', 'lowpct', 110 * $ms), sig('a.php', 'justpct', 60 * $ms),
            sig('a.php', 'justms', 30 * $ms - 1), sig('a.php', 'peak', 41 * $ms, 1), sig('a.php', 'peak', 5 * $ms, 3),
            sig('a.php', 'under', 119_999_999)], 'gc' => [sig('a.php', 'up', 20 * $ms)]],
    );
    $want = ['sleep|a.php|gone' => 'resolved', 'sleep|a.php|new' => 'new', 'sleep|a.php|up' => 'increased',
        'sleep|a.php|down' => 'decreased', 'sleep|a.php|justpct' => 'increased'];
    check(count($s) === count($want), 'signal set: ' . implode(',', array_keys($s)));
    foreach ($want as $k => $status) {
        check($s[$k]['status'] === $status, "signal $k");
    }
    $m = $s['sleep|a.php|new']['exposed_ns'];
    check($m['base'] === 0 && $m['head'] === 15 * $ms && $m['delta'] === 15 * $ms && $m['pct'] === null, 'new signal metric');
    $m = $s['sleep|a.php|gone']['exposed_ns'];
    check($m['head'] === 0 && $m['delta'] === -30 * $ms && abs($m['pct'] + 100) < 1e-9, 'resolved signal metric');
    $m = $s['sleep|a.php|up']['exposed_ns'];
    check($m['delta'] === 10 * $ms && abs($m['pct'] - 50) < 1e-9, 'increased signal metric (10 ms inclusive)');
    check($s['sleep|a.php|down']['exposed_ns']['delta'] === -10 * $ms, 'decreased signal metric');
    check(isset($s['sleep|a.php|up']['kind'], $s['sleep|a.php|up']['file'], $s['sleep|a.php|up']['method']), 'signal identity fields');
    [$j, $c] = jdiff(report(), report([], [], null, ['sleep' => [sig('tests/A.php', 'testA', 900 * $ms)], 'gc' => [sig('tests/A.php', 'testA', 50 * $ms)]]), ['--fail-on-regression']);
    check($c === 0 && $j['regressions'] === [] && count($j['signals']) === 2, 'signals are not gated and kinds stay separate');
    [$j] = jdiff(report([], [], null, []), report([], [], null, []));
    check($j['signals'] === [], 'empty signals');

    // Unknown additive fields are tolerated; all-excluded reports are valid.
    $extra = with(with(report(['lazy_loading_calls' => 3]), ['new_top'], ['x' => 1]), ['signals', 'brand_new_kind'], [sig('tests/A.php', 'testA', 20 * $ms)]);
    [$j, $c] = jdiff(report(), $extra);
    check($c === 0 && $j['schema'] === 'dawdle-diff/1', 'additive fields');
    $empty = report([], ['excluded' => [['case_index' => 1, 'file' => 'tests/A.php', 'method' => 'testA', 'reason' => 'fiber']], 'slowest' => []]);
    $empty['files'] = new stdClass();
    $empty['signals'] = new stdClass();
    $empty['totals'] = ['tests' => 0, 'invalid_tests' => 1, 'clipped_tests' => 0, 'wall_ns' => 0, 'layers_ns' => new stdClass()];
    $emptyJson = json_encode($empty);
    [$j, $c] = jdiff($emptyJson, report(), ['--fail-on-regression']);
    check($c === 1 && $j['regressions'] === ['wall_ns', 'sql_ops'], 'all-excluded base accepted');
    check(metric($j, 'totals', 'sql_ops')['base'] === 0 && metric($j, 'totals', 'wall_ns')['base'] === 0, 'all-excluded base metrics are zero');
    check(count(array_filter($j['warnings'], static fn($w) => str_contains($w, 'invalid_tests'))) >= 1, 'all-excluded warns');
    [$j, $c] = jdiff(report(), $emptyJson);
    check($c === 0 && metric($j, 'totals', 'sql_ops')['head'] === 0 && $j['files']['tests/A.php']['status'] === 'removed', 'all-excluded head');
    [$j, $c] = jdiff($emptyJson, $emptyJson, ['--fail-on-regression']);
    check($c === 0 && $j['regressions'] === [], 'both all-excluded');

    // Invalid input: exit 2, nothing on stdout, a diagnostic on stderr, never a partial result.
    $bad = ['not json' => '{nope', 'empty file' => '', 'trailing garbage' => json_encode(report()) . ' x',
        'array root' => '[]', 'scalar root' => '1', 'null root' => 'null'];
    $bad['excluded with signals'] = with($empty, ['signals'], report()['signals']);
    foreach ([
        'scope' => [false, null], 'excluded' => [42, [[]]], 'slowest' => ['bad', [[]]],
        'slowest:0:wall_ns' => [-1], 'slowest:0:case_index' => [0, 5],
        'schema' => [null, 1, 'dawdle/2'], 'php' => [null, 8, ''],
        'runner_ns' => ['x', -5], 'runner_exit' => ['0', 0.5], 'min_ms' => ['10', -1],
        'totals' => [null, [1]], 'totals:wall_ns' => ['5', 1.5, -1, true, null],
        'totals:tests' => ['4', 3], 'totals:invalid_tests' => [-1], 'totals:clipped_tests' => [0.5, 5],
        'totals:sql_ops' => [-1, 200], 'totals:sleeps' => ['x'], 'totals:gc_calls' => [null],
        'totals:layers_ns' => [5, []], 'totals:layers_ns:body' => ['x', -1, 1.5, 42],
        'files' => [3, [fileMetrics(1, 1)]], 'files:tests/A.php' => [3],
        'files:tests/A.php:wall_ns' => [null, '1', -1], 'files:tests/A.php:sql_ops' => [null, 1.5],
        'files:tests/A.php:tests' => ['x', -2], 'signals' => ['x', []],
        'signals:sleep' => ['x', ['a' => sig('a', 'b', 1)]], 'signals:sleep:0' => ['x'],
        'signals:sleep:0:file' => [null, 1, 'absent.php'], 'signals:sleep:0:method' => [null, 1],
        'signals:sleep:0:case_index' => [null, 0, '1', 5], 'signals:sleep:0:exposed_ns' => [null, '5', -5, 1.5],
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

    // --out and paths.
    $bf = write('base.json', report());
    $hf = write('head.json', report(['wall_ns' => 1_300_000_000]));
    [$c, $o] = dawdle(['--out', 'human.json', $bf, $hf]);
    check($c === 0 && str_contains($o, 'Dawdle diff') && json_decode(file_get_contents("$dir/human.json"))->schema === 'dawdle-diff/1', 'human with --out');
    [$c, $o] = dawdle(['--format=json', '--out', "$dir/res ult.json", $bf, $hf]);
    check($c === 0 && $o === file_get_contents("$dir/res ult.json") && json_decode($o, true)['schema'] === 'dawdle-diff/1', '--out equals stdout');
    $before = file_get_contents("$dir/res ult.json");
    [$c, $o, $e] = dawdle(['--format=json', '--out', "$dir/res ult.json", $hf, $bf]);
    check($c === 2 && $e !== '' && file_get_contents("$dir/res ult.json") === $before, 'existing --out is kept');
    [$c] = dawdle(['--format=json', "--out=$dir/eq.json", $bf, $hf]);
    check($c === 0 && is_file("$dir/eq.json") && (fileperms("$dir/eq.json") & 0o077) === 0, '--out=path private file');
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
