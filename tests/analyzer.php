<?php
declare(strict_types=1);

require __DIR__ . '/reader.php';
require dirname(__DIR__) . '/src/spool.php';

use function Dawdle\{growthTime, human};

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function fails(callable $f): bool
{
    try {
        $f();
    } catch (RuntimeException | InvalidArgumentException) {
        return true;
    }
    return false;
}

$growing = $flat = $fresh = [];
for ($i = 1; $i <= 50; $i++) {
    $growing[] = ['visits' => $i, 'revisited' => $i - 1, 'ns' => 10];
    $flat[] = ['visits' => 50, 'revisited' => 50, 'ns' => 10];
    $fresh[] = ['visits' => $i, 'revisited' => 0, 'ns' => 10];
}
check(growthTime($growing) === 500, 'linear visits');
check(growthTime($flat) === 0, 'flat visits');
check(growthTime($fresh) === 0, 'no revisits');
check(growthTime([...$growing, ['visits' => 0, 'revisited' => 0, 'ns' => 0], ...$growing]) === 1000, 'reset');
check(growthTime(array_slice($growing, 0, 15)) === 0, 'too short');

$f = tempnam(sys_get_temp_dir(), 'dawdle-');
try {
    foreach (["END\n", "END\t1\n", "T\t12\n", '', "\n", ".\nEND\n"] as $x) {
        file_put_contents($f, $x);
        check(fails(fn() => analyze($f)), 'incomplete trace');
    }
    check(fails(fn() => analyze($f, -1.0)), 'negative min_ms');
    check(fails(fn() => analyze($f, NAN)), 'nan min_ms');

    // One valid case taking 20 ms, split in Sleep (15 ms) and Case (5 ms).
    $case = "T\t20000000\t0\t0\t0\t0\t0\t0\tTest.php\tTest\ttestSlow\tTest.php:7\t\n"
        . "X\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n" . RUNTIME_ROW . "G\tCase\t1\t5000000\t20000000\nG\tSleep\t1\t15000000\t15000000\n.\n";
    $ok = fn(string $body) => file_put_contents($f, $body . "END\n");

    $ok($case);
    $r = analyze($f);
    check($r['schema'] === 'dawdle/2' && $r['min_ms'] === 10.0 && $r['frameworks'] === [] && $r['database_drivers'] === [], 'envelope');
    $sleep = found($r, 'sleep')[0];
    check($sleep['site'] === 'Test.php:7' && !isset($sleep['packages']) && $sleep['cases'] === 1 && $sleep['files'] === 1
        && $sleep['examples'][0]['method'] === 'testSlow', 'sleep site');
    check($r['totals']['tests'] === 1 && $r['files']['Test.php']['wall_ns'] === 20000000, 'totals');

    check(analyze($f, 16.0)['findings'] === [], 'threshold excludes');
    check(found(analyze($f, 15.0), 'sleep') !== [], 'threshold is inclusive');
    // The case's own 5 ms are a quarter of its time and nothing explains them.
    check(array_column(analyze($f, 0.0)['findings'], 'kind') === ['sleep', 'hotspot'], 'zero reports only non-zero exposure');
    check(str_starts_with(analyze($f, 0.0)['findings'][1]['advice'], Dawdle\NO_CAUSE), 'the terminal recognizes advice without a cause');

    foreach (Dawdle\BOUNDARIES as $kind => [$event]) {
        $row = "$event\t1\t15000000\t15000000\tTest.php:8\tvendor/lib\t0" . (['redis' => "\t0", 'outbound_http' => "\t0\t0\t0"][$kind] ?? '');
        $ok(str_replace("Sleep\t1\t15000000\t15000000", $row, $case));
        // Boundaries without a diagnosis of their own are located hotspots on their layer.
        $shown = analyze($f, 15.0)['findings'][0];
        check($shown['kind'] === ($kind === 'outbound_http' ? $kind : 'hotspot') && ($shown['layer'] ?? $kind) === $kind
            && $shown['site'] === 'Test.php:8' && $shown['packages'] === ['vendor/lib'] && $shown['calls'] === 1, "$kind inclusive threshold");
        $hidden = analyze($f, 15.001);
        check($hidden['findings'] === [] && $hidden['totals']['layers_ns'][$kind] === 15000000, "$kind threshold");
    }
    foreach (["Redis\t1\t15000000\t15000000\t\t\t0\t2", "OutboundHttp\t1\t15000000\t15000000\t\t\t0\t6000000\t0\t0",
        "Blade\t1\t15000000\t15000000", "Blade\t1\t15000000\t15000000\t\t0", "Bus\t1\t15000000\t15000000\t\t\t0\t0",
        "Mailer\t1\t15000000\t15000000\t\t\t15000001", "Mailer\t1\t15000000\t15000000\tx.php:1\tnot-a-package\t0",
        "OutboundHttp\t1\t15000000\t15000000\t\t\t0\t0\t1\t999999", "OutboundHttp\t1\t15000000\t15000000\t\t\t0\t0\t0\t1000000"] as $bad) {
        $ok(str_replace("Sleep\t1\t15000000\t15000000", $bad, $case));
        check(fails(fn() => analyze($f)), 'invalid boundary measurement');
    }

    // The outside block: balanced layers, positional phases, footer only after it.
    $outside = "O\t3000\t1000\t500\t1\t2000\tboot.php:3\tsymfony/process\tsqlite mysqli\nG\tOther\t0\t1000\t0\nG\tWait\t1\t2000\t2000\n.\n";
    $ok($case . $outside);
    $r = analyze($f);
    $o = $r['outside'];
    check($o['wall_ns'] === 3000 && $o['between_ns'] === 1500 && $o['layers_ns']['process'] === 2000
        && $o['spawns'] === 1 && $o['max_wait_site'] === 'boot.php:3' && $o['max_wait_packages'] === ['symfony/process'], 'outside block');
    // The process's drivers head the report, sorted, and never enter the additive outside block.
    check($r['database_drivers'] === ['mysqli', 'sqlite'] && !isset($o['database_drivers'])
        && array_slice(array_keys($r), 8, 3) === ['frameworks', 'database_drivers', 'totals'], 'database drivers');
    foreach ([str_replace("O\t3000", "O\t3001", $outside), str_replace("1000\t500", "2600\t500", $outside),
        str_replace("2000\tboot", "2001\tboot", $outside), $outside . $outside, str_replace(".\n", '', $outside),
        $outside . $case, str_replace("\tsqlite mysqli", '', $outside), str_replace('sqlite mysqli', 'sqlite My-SQL', $outside),
        str_replace('sqlite mysqli', 'sqlite  mysqli', $outside)] as $bad) {
        $ok($case . $bad);
        check(fails(fn() => analyze($f)), 'invalid outside block');
    }

    // A killed process: no footer, maybe an unfinished record or line. Keep completed cases only.
    foreach (['', substr($case, 0, 60), substr($case, 0, -2), $case . $outside, substr($outside, 0, -2)] as $cut) {
        file_put_contents($f, $case . $case . $cut);
        $r = analyze($f);
        $kept = $cut === $case . $outside ? 3 : 2;
        check($r['partial'] && $r['incomplete_processes'] === 1 && $r['totals']['tests'] === $kept, 'missing footer');
    }
    $ok($case);
    check(!analyze($f)['partial'], 'complete trace');
    file_put_contents($f, $case . "G\tSleep\t1\t1\t1\n" . substr($case, 0, 60));
    check(fails(fn() => analyze($f)), 'malformed record before the cut');
    $ok(str_replace('20000000', '19999999', $case));
    check(fails(fn() => analyze($f)), 'unbalanced timing');
    $ok($case . "G\tSleep\t1\t1\t1\n");
    check(fails(fn() => analyze($f)), 'group outside case');
    $ok(str_replace("1\t5000000", "1\t-5", $case));
    check(fails(fn() => analyze($f)), 'negative number');

    file_put_contents($f, $case . "END\nT\n");
    check(fails(fn() => analyze($f)), 'data after footer');

    // CPU is in the suite, the file and the slowest cases, never in an excluded case or the layers.
    $ok(str_replace(RUNTIME_ROW, str_replace("\t0\t0\n", "\t7\t3\n", RUNTIME_ROW), $case) . "I\tfiber\tTest.php\tbad\n" . $case);
    $r = analyze($f);
    foreach ([$r['totals'], $r['files']['Test.php'], $r['slowest'][0]] as $m) {
        check($m['cpu_ns'] === 7 && $m['child_cpu_ns'] === 3, 'CPU time');
    }
    // A case whose CPU could not be read keeps everything else, and the sums do not pass for complete.
    $ok($case . str_replace("\t0\t0\n" . 'G', "\nG", $case));
    $r = analyze($f);
    check($r['totals']['tests'] === 2 && $r['totals']['wall_ns'] === 40000000 && !isset($r['totals']['cpu_ns']) && !isset($r['files']['Test.php']['cpu_ns'])
        && array_map(static fn(array $c): bool => isset($c['cpu_ns']), $r['slowest']) === [true, false], 'CPU not read in one case');

    $ok($case . $case);
    $r = analyze($f);
    $sleep = found($r, 'sleep')[0];
    check($r['totals']['tests'] === 2 && $sleep['cases'] === 2 && $sleep['exposed_ns'] === 30000000
        && array_column($sleep['examples'], 'case_index') === [1, 2], 'two cases, one finding');

    $ok(str_replace('Test.php', '/sibling/Unit/Test.php', $case) . str_replace('Test.php', '/sibling/Feature/Test.php', $case));
    $files = array_keys(analyze($f)['files']);
    check(count($files) === 2 && str_ends_with($files[0], 'Unit/Test.php') && str_ends_with($files[1], 'Feature/Test.php'), 'external paths');
    $ok("I\tfiber\tTest.php\tbad\n");
    $partial = analyze($f);
    check($partial['totals']['tests'] === 0 && $partial['totals']['invalid_tests'] === 1, 'all cases excluded');
    $ok(str_replace('Sleep', 'DBAL', $case));
    check(analyze($f)['totals']['db_without_pdo_tests'] === 1, 'database without PDO');

    // Ranking keeps the ten largest of many cases.
    $many = '';
    for ($i = 1; $i <= 45; $i++) {
        $s = 10000000 + $i;
        $many .= "T\t$s\t0\t0\t0\t0\t0\t0\tT$i.php\tT\tm\tT$i.php:3\t\nX\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n" . RUNTIME_ROW . "G\tCase\t1\t0\t$s\nG\tSleep\t1\t$s\t$s\n.\n";
    }
    $ok($many);
    $r = analyze($f);
    // No top ten per kind: every site above the threshold is a finding.
    $sleeps = found($r, 'sleep');
    check(count($sleeps) === 45 && $sleeps[0]['exposed_ns'] === 10000045 && $sleeps[0]['site'] === 'T45.php:3', 'ranking');
    check(count($r['slowest']) === 10 && $r['slowest'][0]['case_index'] === 45, 'slowest cases');
    check(count($r['files']) === 45 && array_key_first($r['files']) === 'T45.php', 'files ordered by wall time');

    $ok($case);
    ob_start();
    human(analyze($f));
    $out = ob_get_clean();
    check(str_contains($out, "Dawdle: 1 test, 20 ms in tests, 30 ms in total, runner exit 0\n")
        && str_contains($out, "  Tests sleeping: 15 ms, 75.0% of test time\n  1 test in 1 file\n")
        && str_contains($out, "  Open     Test.php:7\n  Seen in  Test.php::testSlow\n"), 'human finding');
    ob_start();
    human(analyze($f, 100.0));
    check(str_contains(ob_get_clean(), 'Nothing above 100 ms stands out.'), 'human empty');
} finally {
    unlink($f);
}
// A process that died before writing its header counts as incomplete, with no cases.
$spool = sys_get_temp_dir() . '/dawdle-spool-' . getmypid();
mkdir($spool, 0700);
try {
    file_put_contents("$spool/1-0.trace", "W\t5\n" . $case . "END\n");
    file_put_contents("$spool/2-0.trace", '');
    $r = Dawdle\readSpool($spool, 10.0, serial: false);
    check($r['partial'] === true && $r['incomplete_processes'] === 1 && $r['totals']['tests'] === 1, 'empty trace is an incomplete process');
    file_put_contents("$spool/2-0.trace", "garbage\n");
    check(fails(fn() => Dawdle\readSpool($spool, 10.0, serial: false)), 'invalid header stays an error');
} finally {
    array_map('unlink', glob("$spool/*") ?: []);
    rmdir($spool);
}
echo "OK: analyzer\n";
