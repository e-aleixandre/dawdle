<?php

declare(strict_types=1);

require __DIR__ . '/reader.php';

function expect(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

/** One 10 ms case; all times below are nanoseconds. */
function sample(array $events = [], string $context = RUNTIME_ROW, int $setup = 0, string $class = 'Sample'): string
{
    $self = 10_000_000;
    $rows = '';
    foreach ($events as $name => [$calls, $time]) {
        $self -= $time;
        $rows .= "G\t$name\t$calls\t$time\t$time\n";
    }
    return "T\t10000000\t0\t0\t0\t0\t$setup\t0\tTest.php\t$class\ttestRun\t\nX\t0\t0\t0\t0\t0\t\t\n"
        . $context . $rows . "G\tCase\t1\t$self\t10000000\n.\n";
}

function signals(string $cases, float $min = 0.0): array
{
    $fp = fopen('php://memory', 'w+');
    fwrite($fp, $cases . "END\n");
    rewind($fp);
    return Dawdle\readTrace($fp, $min)['signals'];
}

function runtimeRow(int $growth, int $collected = 0): string
{
    $start = max(0, -$growth);
    $end = max(0, $growth);
    $peak = max($start, $end);
    return "M\t$start\t$end\t$start\t$peak\t$collected\t0\t0\t0\t\n";
}

$gc = ['GC' => [3, 5_000_000]];
$low = sample($gc, runtimeRow(0, 299));
expect(isset(signals($low, 5)['gc_thrashing']) && !signals($low, 5.01), 'inclusive GC threshold');
expect(!isset(signals(sample($gc, runtimeRow(0, 300)))['gc_thrashing']), 'efficient collections');
expect(isset(signals(sample(['GC' => [10, 100]], runtimeRow(0, 5000)))['gc_thrashing']), 'frequent GC');

$large = sample([], runtimeRow(4 << 20));
$small = sample([], runtimeRow(2 << 20));
expect(!signals($large) && !signals(sample() . $large, 11), 'warm-up and min_ms');
expect(signals(sample() . $large)['memory_retention'][0]['scope'] === 'case', 'case retention');
$series = sample() . str_repeat($small, 8);
$file = signals($series, 80)['memory_retention'][0];
expect($file['scope'] === 'file' && $file['retained_bytes'] === 16 << 20 && $file['case_index'] === 2, 'file retention');
expect(!signals($series . sample([], runtimeRow(-1))), 'signed release cancels growth');
expect(count(signals(sample() . str_repeat($large, 4))['memory_retention']) === 4, 'no duplicate witnesses');
expect(signals(sample() . str_repeat($large, 4), 11)['memory_retention'][0]['scope'] === 'file', 'filtered case fallback');

$fixed = signals(sample(['Sleep' => [1, 1000]]))['sleep'][0];
$poll = signals(sample(['Sleep' => [5, 1000]]))['sleep'][0];
expect($fixed['pattern'] === 'fixed' && $poll['pattern'] === 'polling', 'repeated sleeps');
expect(str_contains(Dawdle\tip('sleep', $poll), 'do not freeze'), 'safe polling advice');
expect(!isset(signals(sample(['Wait' => [1, 1]]))['wait_or_spawn'][0]['first_site']), 'no synthetic site');

$autoload = sample(['Autoload' => [50, 5_000_000]], runtimeRow(5 << 20));
expect(!signals(sample() . $autoload), 'cold autoload control');
echo "OK: runtime signals\n";

$boot = sample(['AppRefresh' => [1, 2_000_000], 'AppBoot' => [1, 1_000_000]]);
expect(signals($boot, 3)['over_booted_test'][0]['boots'] === 1 && !signals($boot, 3.1), 'exclusive boot cost, nested calls');
foreach (['Request', 'Direct', 'Prepare', 'Connection', 'Spawn'] as $activity) {
    $active = sample(['InitContainer' => [1, 500], $activity => [1, 10]]);
    expect(!isset(signals($active)['over_booted_test']), "boot control $activity");
}
expect(isset(signals(sample(['RefreshDatabase' => [1, 500]]))['over_booted_test']), 'unused database reset');
expect(isset(signals(sample(['AppRefresh' => [5, 500]]))['kernel_reboot_churn']), 'repeated Laravel refresh');
expect(!isset(signals(sample(['InitContainer' => [4, 500]]))['kernel_reboot_churn']), 'below churn threshold');

$heavy = ['visits' => 200, 'revisited' => 160, 'ns' => 10];
$three = array_fill(0, 3, $heavy);
expect(Dawdle\heavyMap([...$three, $heavy])['exposed_ns'] === 40, 'persistent heavy revisits');
foreach ([['visits' => 199], ['revisited' => 159]] as $drop) {
    expect(Dawdle\heavyMap([...$three, $drop + $heavy, ...$three]) === null, 'heavy visits must be contiguous');
}

$fixture = fn(int $ns, string $class = 'Sample', int $loads = 1) => sample(['Setup' => [1, $ns]],
    RUNTIME_ROW . "A\t0\t0\t0\t$loads\t$ns\n", $ns, $class);
$two = str_repeat($fixture(7_000_000), 2);
$cases = $two . $fixture(6_999_999) . $fixture(7_000_000, 'Other') . $fixture(7_000_000, loads: 2);
expect(!signals($cases), 'do not pool unrelated classes, patterns or light setups');
$cases .= $fixture(7_000_000);
expect(signals($cases, 21)['repeated_fixture_world'][0]['shared_cases'] === 3 && !signals($cases, 21.1), 'combined setup exposure');
$bootSetup = sample(['Setup' => [1, 200_000], 'AppRefresh' => [1, 9_000_000]], RUNTIME_ROW . "A\t0\t0\t1\t0\t200000\n", 9_200_000);
expect(!isset(signals(str_repeat($bootSetup, 3))['repeated_fixture_world']), 'factory does not inherit boot time');
echo "OK: suite signals\n";

function databaseCase(int $max, int $count, int $stalled): string
{
    $measurements = "D\t$max\t$count\t$stalled\t0\t0\t0\t\t\n";
    return "T\t1000000000\t0\t0\t0\t0\t0\t0\tTest.php\tTest\tqueries\t\nX\t0\t0\t0\t0\t0\t\t\n"
        . RUNTIME_ROW . $measurements . "G\tExecute\t1000\t700000000\t700000000\nG\tCase\t1\t300000000\t1000000000\n.\n";
}

$blocked = databaseCase(250_000_000, 2, 500_000_000);
expect(signals($blocked, 250)['sql_lock_or_stall'][0]['stalled_ops'] === 2 && !signals($blocked, 251), 'min_ms applies to single op');
expect(!signals(databaseCase(249_999_999, 0, 0)) && !signals(databaseCase(250_000_000, 1, 250_000_000)), 'fast or not dominant');
$reset = sample(['Direct' => [1, 500]], RUNTIME_ROW . "D\t500\t0\t0\t0\t1\t500\t\t\n");
expect(signals($reset)['destructive_db_reset'][0]['truncate_ops'] === 1 && !signals($reset, 1), 'truncate cost');
$debug = sample(['SymfonyProfiler' => [1, 500], 'DoctrineLogger' => [3, 1000]]);
expect(signals($debug)['profiler_in_test'][0]['calls'] === 4 && !signals($debug, 1), 'collector counts and threshold');
try {
    signals(databaseCase(700_000_001, 1, 700_000_001));
    throw new LogicException('Impossible stall accepted');
} catch (RuntimeException $error) {
    expect(str_contains($error->getMessage(), 'PDO'), 'reject impossible stall');
}
echo "OK: database signals\n";

/** Three transport calls with two library back-off sleeps between them, optionally with a child. */
function retryCase(string $extra = '', int $extraNs = 0, int $retryNs = 4_000_000): string
{
    $case = 10_000_000 - 1_000_000 - 4_000_000 - $extraNs;
    $retries = $retryNs ? 2 : 0;
    return "T\t10000000\t0\t0\t0\t0\t0\t0\tTest.php\tSample\ttestRun\t\nX\t0\t0\t0\t0\t0\t\t\n" . RUNTIME_ROW
        . "G\tOutboundHttp\t3\t1000000\t1000000\tTest.php:4\t0\t0\t$retries\t$retryNs\nG\tSleep\t2\t4000000\t4000000\n"
        . $extra . "G\tCase\t1\t$case\t10000000\n.\n";
}

$retried = signals(retryCase());
expect($retried['sleep'][0]['pattern'] === 'http_retry' && $retried['outbound_http'][0]['exposed_ns'] === 5_000_000
    && $retried['outbound_http'][0]['retry_sleeps'] === 2, 'library back-off is an HTTP retry');
expect(str_contains(Dawdle\tip('outbound_http', $retried['outbound_http'][0]), 'back-off')
    && str_contains($retried['sleep'][0]['recommendation'], 'failing request'), 'retry advice');
$child = signals(retryCase("G\tSpawn\t1\t1000\t1000\n", 1000))['sleep'][0];
expect($child['pattern'] === 'polling', 'a running child keeps the polling interpretation');
$deliberate = signals(retryCase(retryNs: 0))['sleep'][0];
expect($deliberate['pattern'] === 'fixed', 'sleeps outside library back-off are not retries');
echo "OK: transport retry signals\n";
