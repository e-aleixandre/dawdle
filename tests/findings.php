<?php

declare(strict_types=1);

require __DIR__ . '/reader.php';
require dirname(__DIR__) . '/src/spool.php';
require dirname(__DIR__) . '/src/input.php';
require dirname(__DIR__) . '/src/shard.php';

function expect(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

/**
 * One case, 10 ms by default; all times below are nanoseconds. Its own code
 * (layer other) takes whatever the events leave of the wall time.
 * @param array<string, array{int, int}> $events Event => [calls, exclusive time].
 */
function sample(array $events = [], string $context = RUNTIME_ROW, int $setup = 0, string $class = 'Sample', int $wall = 10_000_000,
    string $site = '', string $packages = '', string $file = 'Test.php', int $peak = 0, string $hash = "\t", string $method = 'testRun', int $http = 0, string $costs = "0\t0"): string
{
    $self = $wall;
    $rows = '';
    foreach ($events as $name => [$calls, $time]) {
        $self -= $time;
        $rows .= "G\t$name\t$calls\t$time\t$time\n";
    }
    return "T\t$wall\t0\t0\t0\t$peak\t$setup\t$http\t$file\t$class\t$method\t$site\t$packages\nX\t0\t0\t0\t0\t0\t$hash\t$costs\t\t\t0\t0\n"
        . $context . $rows . "G\tCase\t1\t$self\t$wall\n.\n";
}

/** The report the CLI builds from one serial trace of these cases. */
function report(string $cases, float $min = 0.0): array
{
    $fp = fopen('php://memory', 'w+');
    fwrite($fp, $cases . "END\n");
    rewind($fp);
    $aggregate = new Dawdle\Aggregate();
    $aggregate->append(Dawdle\readTrace($fp));
    return $aggregate->summary($min * 1e6);
}

/** Located findings by kind, without hotspots on whole layers: those only say where the time is. */
function findings(string $cases, float $min = 0.0): array
{
    $byKind = [];
    foreach (report($cases, $min)['findings'] as $f) {
        if (!isset($f['top_files'])) {
            $byKind[$f['kind']][] = $f;
        }
    }
    return $byKind;
}

function runtimeRow(int $growth, int $collected = 0): string
{
    $start = max(0, -$growth);
    $end = max(0, $growth);
    $peak = max($start, $end);
    return "M\t$start\t$end\t$start\t$peak\t$collected\t0\t0\t0\t\t\t0\t0\n";
}

$gc = ['GC' => [3, 5_000_000]];
$low = sample($gc, runtimeRow(0, 299));
expect(isset(findings($low, 5)['gc_thrashing']) && !report($low, 5.01)['findings'], 'inclusive GC threshold');
expect(!isset(findings(sample($gc, runtimeRow(0, 300)))['gc_thrashing']), 'efficient collections');
expect(isset(findings(sample(['GC' => [10, 100]], runtimeRow(0, 5000)))['gc_thrashing']), 'frequent GC');

// Collections that code asks for: by the library that calls gc_collect_cycles(), or the application's own line.
$asked = static fn(array $rows, int $calls = 12, int $ns = 6_000_000): string => sample(['GC' => [$calls, $ns]], runtimeRow(0)
    . ($rows ? "Q\t" . array_sum(array_column($rows, 0)) . "\t" . array_sum(array_column($rows, 1)) . "\t0\n" : '')
    . implode('', array_map(static fn(array $row): string => "Q\t" . implode("\t", $row) . "\n", $rows)), wall: max(10_000_000, 2 * $ns));
$library = 'symfony/framework-bundle phpunit/phpunit';
$case = $asked([[4, 1_000_000, 'tests/A.php:3', 'symfony/framework-bundle'], [5, 3_000_000, 'tests/A.php:9', $library], [1, 500_000, 'tests/A.php:20', '']]);
$gc = findings($case . $case);
$byCaller = array_column($gc['explicit_gc'], null, 'calls');
$symfony = $byCaller[18] ?? [];
expect(count($byCaller) === 2 && $symfony['packages'] === ['symfony/framework-bundle'] && !isset($symfony['site']) && $symfony['cases'] === 2
    && $symfony['exposed_ns'] === 8_000_000 && $symfony['examples'][0]['calls'] === 9 && $symfony['examples'][0]['site'] === 'tests/A.php:9',
    'one finding per library, whatever line reaches it');
expect($byCaller[2]['site'] === 'tests/A.php:20' && !isset($byCaller[2]['packages']) && !str_contains($byCaller[2]['advice'], 'Symfony'),
    'the application asks at its own line');
expect(str_contains($symfony['advice'], '18 calls, 0.4 ms on average') && str_contains($symfony['advice'], 'on purpose'), 'how often and how much');
// Frequent collections are only the ones PHP starts: a case's calls, time and yield without the requested ones, before the threshold.
$own = static fn(int $requested, int $collected, int $calls = 12): array => findings(sample(['GC' => [$calls, 6_000_000]],
    runtimeRow(0, $collected) . "Q\t$requested\t2000000\t$collected\nQ\t$requested\t2000000\ttests/A.php:3\t\n"));
$automatic = $own(2, 0)['gc_thrashing'][0];
expect($automatic['exposed_ns'] === 4_000_000 && $automatic['examples'][0]['gc_calls'] === 10 && !isset($automatic['explicit_gc_ns'])
    && str_contains($automatic['advice'], 'object graphs'), 'only automatic collections are frequent');
expect(!isset($own(10, 0)['gc_thrashing']) && isset($own(9, 5000)['gc_thrashing']) && $own(9, 5000)['gc_thrashing'][0]['examples'][0]['gc_collected'] === 0,
    'the threshold and the yield leave requested collections out');
expect(!isset(findings($asked([]))['explicit_gc']), 'no caller, nothing requested');
expect(!array_filter(report($asked([[12, 6_000_000, '', $library]]))['findings'], static fn(array $f): bool => ($f['layer'] ?? '') === 'gc'),
    'the caller explains the gc layer');
foreach ([[13, 1, '', ''], [1, 6_000_001, '', '']] as $row) {
    try {
        report($asked([$row]));
        expect(false, 'more requested than collected');
    } catch (RuntimeException $e) {
        expect($e->getMessage() === 'Unbalanced garbage collection', $e->getMessage());
    }
}

// Many callers below the threshold: only the layer can say that code asks for them, with no place to name.
$gcLayer = static fn(array $report): array => array_column(found($report, 'hotspot'), null, 'layer')['gc'];
$rows = array_map(static fn(int $line): array => [4, 4_000_000, "tests/A.php:$line", ''], [3, 9, 20]);
foreach ([$asked($rows, 12, 12_000_000), implode('', array_map(static fn(array $row): string => $asked([$row], 4, 4_000_000), $rows))] as $cases) {
    $small = report($cases, 10);
    $layer = $gcLayer($small);
    expect($layer['explicit_gc_ns'] === 12_000_000 && !found($small, 'explicit_gc') && !found($small, 'gc_thrashing')
        && str_starts_with($layer['advice'], 'Code asks for 100% of this time with gc_collect_cycles().'), 'callers too small to list');
}
// Other tests' small callers change nothing of a case whose callers are all listed, in one run or after a merge.
$busy = $asked([[6, 14_000_000, 'tests/A.php:3', ''], [6, 13_000_000, 'tests/A.php:9', '']], 12, 27_000_000);
$others = implode('', array_map(static fn(int $line): string => $asked([[1, 5_000_000, "tests/B.php:$line", '']], 1, 5_000_000), range(1, 10)));
$merged = new Dawdle\Aggregate();
foreach ([$busy, $others] as $cases) {
    $merged->append(Dawdle\shardData(json_decode(json_encode(report($cases, 10))), PHP_INT_MAX >> 1));
}
foreach ([report($busy . $others, 10), $merged->summary(10e6)] as $joint) {
    expect(!found($joint, 'gc_thrashing') && array_column(found($joint, 'explicit_gc'), 'exposed_ns') === [14_000_000, 13_000_000]
        && $joint['totals']['explicit_gc_ns'] === 77_000_000, 'requested collections are told once, whatever other tests ask for');
}
// A full table of callers loses who asked, not how much; anywhere else the rows must add up.
$full = static fn(int $clip): string => str_replace("T\t10000000\t0\t", "T\t10000000\t$clip\t",
    sample(['GC' => [40, 6_000_000]], runtimeRow(0) . "Q\t40\t6000000\t0\nQ\t32\t1000\ttests/A.php:3\t\n"));
$report = report($full(16));
expect($report['totals']['clipped_limits'] === ['gc_callers' => 1] && $report['totals']['explicit_gc_calls'] === 40
    && $report['totals']['explicit_gc_ns'] === 6_000_000 && !found($report, 'gc_thrashing')
    && str_starts_with($gcLayer($report)['advice'], 'Code asks for 100%'), 'past the table of callers');
try {
    report($full(0));
    expect(false, 'callers that do not add up');
} catch (RuntimeException $e) {
    expect($e->getMessage() === 'Unbalanced garbage collection', $e->getMessage());
}

// Memory: net retention per file once its cases are in, weighed by the cycle collector's time in them.
$collecting = static fn(int $growth, string $file = 'Test.php'): string => sample(['GC' => [1, 1_000_000]], runtimeRow($growth), file: $file);
$large = $collecting(4 << 20);
$small = $collecting(2 << 20);
expect(!findings($large), 'warm-up');
$case = findings(sample() . $large)['memory_retention'][0] ?? [];
expect(($case['examples'][0]['retained_over'] ?? '') === 'case' && $case['exposed_ns'] === 1_000_000, 'case retention');
// Retained bytes qualify a file, its GC time decides whether it matters: 1 ms of collection stays under --min-ms.
expect(!isset(findings(sample() . $large, 10)['memory_retention']) && isset(findings(sample() . $large, 1)['memory_retention']),
    'retention respects min_ms');
$series = sample() . str_repeat($small, 8);
$file = findings($series)['memory_retention'][0];
$witness = $file['examples'][0];
expect($file['file'] === 'Test.php' && $file['cases'] === 8 && $file['exposed_ns'] === 8_000_000 && $witness['retained_over'] === 'file'
    && $witness['retained_bytes'] === 16 << 20 && $witness['case_retained_bytes'] === 2 << 20 && $witness['case_index'] === 2, 'file retention');
expect(!findings($series . sample([], runtimeRow(-1))), 'signed release cancels growth');
// A block that the next case releases is not retained: the file decides, not the case that grew.
expect(!isset(findings(sample() . $collecting(5 << 20) . $collecting(-(5 << 20)))['memory_retention']), 'released by a later case');
// Without collector time, nothing measures a cost: the bytes stay in the file metrics.
$quiet = report(sample() . sample([], runtimeRow(20 << 20)));
expect(!found($quiet, 'memory_retention') && $quiet['files']['Test.php']['mem_retained_bytes'] === 20 << 20, 'no GC, no finding');
$retained = findings(sample() . str_repeat($large, 4))['memory_retention'];
expect(count($retained) === 1 && $retained[0]['cases'] === 4 && $retained[0]['exposed_ns'] === 4_000_000
    && $retained[0]['examples'][0]['retained_over'] === 'case' && $retained[0]['examples'][0]['retained_bytes'] === 16 << 20,
    'one finding per file');
// 16 MiB kept while waiting 20 s on SQL weighs its 2 ms of GC, below a 5 s sleep elsewhere.
$waiting = sample(['Execute' => [1, 20_000_000_000], 'GC' => [1, 2_000_000]], runtimeRow(16 << 20), wall: 21_000_000_000,
    file: 'Retains.php');
$kinds = array_column(report(sample(file: 'Warm.php') . $waiting . sample(['Sleep' => [1, 5_000_000_000]], wall: 6_000_000_000,
    file: 'Sleeps.php'))['findings'], 'exposed_ns', 'kind');
expect($kinds['memory_retention'] === 2_000_000 && array_search('sleep', array_keys($kinds), true)
    < array_search('memory_retention', array_keys($kinds), true), 'retention does not outrank a real bottleneck');

$fixed = findings(sample(['Sleep' => [1, 1000]]))['sleep'][0];
$poll = findings(sample(['Sleep' => [5, 1000]]))['sleep'][0];
expect($fixed['pattern'] === 'fixed' && $poll['pattern'] === 'polling', 'repeated sleeps');
expect(str_contains($poll['advice'], 'Wait on the condition itself'), 'safe polling advice');
$wait = findings(sample(['Wait' => [1, 1]]))['hotspot'][0];
expect($wait['layer'] === 'process' && !isset($wait['site']) && !isset($wait['packages']), 'no synthetic site');
expect(str_contains($wait['advice'], 'without starting a child process')
    && str_contains(findings(sample(['Spawn' => [1, 1], 'Wait' => [1, 1]]))['hotspot'][0]['advice'], 'starts or waits for a child process'),
    'a wait in a case that starts no child may be for something else');
// Waiting for a response is transport time, once, and never a child process.
$waited = static fn(string $streamSite, string $requestSite = 'Test.php:4'): array => findings(sample(['Sleep' => [1, 1_000_000]], RUNTIME_ROW
    . "G\tOutboundHttp\t3\t0\t1000000\t$requestSite\t\t0\t2000000\t0\t0\nG\tHttpWait\t2\t0\t3000000\t$streamSite\t\t1000000\n"));
$http = $waited('Test.php:4');
expect(!isset($http['hotspot']) && count($http['outbound_http']) === 1 && $http['outbound_http'][0]['exposed_ns'] === 4_000_000
    && $http['outbound_http'][0]['cases'] === 1 && $http['outbound_http'][0]['examples'][0]['stream_wait_ns'] === 1_000_000, 'HTTP waits are transport');
// Another client can own the stream: its wait is never told at the other client's line.
$bySite = array_column($waited('Test.php:9')['outbound_http'], null, 'site');
expect($bySite['Test.php:4']['exposed_ns'] === 3_000_000 && !isset($bySite['Test.php:4']['examples'][0]['stream_wait_ns'])
    && $bySite['Test.php:9']['exposed_ns'] === 1_000_000, 'a stream wait keeps its own caller');
// The same place, known or not, is one finding: a case never counts twice in it.
$unknown = $waited('', '')['outbound_http'];
expect(count($unknown) === 1 && $unknown[0]['cases'] === 1 && count($unknown[0]['examples']) === 1 && $unknown[0]['exposed_ns'] === 4_000_000,
    'a wait and a request without a caller');

$autoload = sample(['Autoload' => [50, 5_000_000]], runtimeRow(5 << 20));
expect(!findings(sample() . $autoload), 'cold autoload control');
echo "OK: runtime findings\n";

$boot = sample(['AppRefresh' => [1, 2_000_000], 'AppBoot' => [1, 1_000_000]]);
$booted = findings($boot, 3)['over_booted_test'][0];
expect($booted['exposed_ns'] === 3_000_000 && $booted['examples'][0]['boots'] === 1 && $booted['framework'] === 'laravel'
    && !findings($boot, 3.1), 'exclusive boot cost, nested calls');
foreach (['Request', 'Direct', 'Prepare', 'Connection', 'Spawn'] as $activity) {
    $active = sample(['InitContainer' => [1, 500], $activity => [1, 10]]);
    expect(!isset(findings($active)['over_booted_test']), "boot control $activity");
}
expect(isset(findings(sample(['RefreshDatabase' => [1, 500]]))['over_booted_test']), 'unused database reset');
expect(isset(findings(sample(['AppRefresh' => [5, 500]]))['kernel_reboot_churn']), 'repeated Laravel refresh');
expect(!isset(findings(sample(['InitContainer' => [4, 500]]))['kernel_reboot_churn']), 'below churn threshold');
// A clipped table only silences the findings that read it: reboots count no SQL template or scan.
$clip = static fn(string $cases, int $tables): string => (string) preg_replace('/^(T\t\d+\t)0\t/m', "\${1}$tables\t", $cases);
expect(isset(findings($clip(sample(['AppRefresh' => [5, 500]]), 7))['kernel_reboot_churn']), 'clipped tables keep reboot churn');

$heavy = ['visits' => 200, 'revisited' => 160, 'ns' => 10];
$three = array_fill(0, 3, $heavy);
expect(Dawdle\heavyMap([...$three, $heavy])['exposed_ns'] === 40, 'persistent heavy revisits');
foreach ([['visits' => 199], ['revisited' => 159]] as $drop) {
    expect(Dawdle\heavyMap([...$three, $drop + $heavy, ...$three]) === null, 'heavy visits must be contiguous');
}

$fixture = fn(int $ns, string $class = 'Sample', int $loads = 1) => sample(['Setup' => [1, $ns]],
    RUNTIME_ROW . "A\t0\t0\t0\t$loads\t$ns\t0\n", $ns, $class);
$two = str_repeat($fixture(7_000_000), 2);
$cases = $two . $fixture(6_999_999) . $fixture(7_000_000, 'Other') . $fixture(7_000_000, loads: 2);
expect(!findings($cases), 'do not pool unrelated classes, patterns or light setups');
$cases .= $fixture(7_000_000);
$world = findings($cases, 21)['repeated_fixture_world'][0] ?? [];
expect(isset(findings($clip($cases, 1), 21)['repeated_fixture_world']), 'clipped SQL templates keep fixture worlds');
expect(($world['cases'] ?? 0) === 3 && $world['file'] === 'Test.php' && $world['examples'][0]['shared_cases'] === 3
    && !findings($cases, 21.1), 'combined setup exposure');
$bootSetup = sample(['Setup' => [1, 200_000], 'AppRefresh' => [1, 9_000_000]], RUNTIME_ROW . "A\t0\t0\t1\t0\t200000\t0\n", 9_200_000);
expect(!isset(findings(str_repeat($bootSetup, 3))['repeated_fixture_world']), 'factory does not inherit boot time');
echo "OK: suite patterns\n";

function databaseCase(int $max, int $count, int $stalled): string
{
    $measurements = "D\t$max\t$count\t$stalled\t0\t0\t0\t0\tTest.php:5\t\t\t\n";
    return "T\t1000000000\t0\t0\t0\t0\t0\t0\tTest.php\tTest\tqueries\t\t\nX\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n"
        . RUNTIME_ROW . $measurements . "G\tExecute\t1000\t700000000\t700000000\nG\tCase\t1\t300000000\t1000000000\n.\n";
}

$blocked = databaseCase(250_000_000, 2, 500_000_000);
$slow = findings($blocked, 500)['slow_sql'][0];
expect($slow['stalled_ops'] === 2 && $slow['max_sql_op_ns'] === 250_000_000 && $slow['site'] === 'Test.php:5'
    && !findings($blocked, 500.001), 'stalled time against the suite threshold');
expect(!findings(databaseCase(249_999_999, 0, 0)) && !findings(databaseCase(250_000_000, 1, 250_000_000)), 'fast or not dominant');
$reset = sample(['Direct' => [1, 500]], RUNTIME_ROW . "D\t500\t0\t0\t0\t1\t500\t0\t\t\t\t\n");
expect(findings($reset)['destructive_db_reset'][0]['examples'][0]['truncate_ops'] === 1 && !findings($reset, 1), 'truncate cost');
$debug = sample(['SymfonyProfiler' => [1, 500], 'DoctrineLogger' => [3, 1000]]);
$profiler = findings($debug)['profiler_in_test'][0];
expect($profiler['calls'] === 4 && $profiler['collectors'] === ['SymfonyProfiler', 'DoctrineLogger']
    && str_contains($profiler['advice'], 'collect: false') && !findings($debug, 1), 'collector counts and threshold');
try {
    report(databaseCase(700_000_001, 1, 700_000_001));
    throw new LogicException('Impossible stall accepted');
} catch (RuntimeException $error) {
    expect(str_contains($error->getMessage(), 'PDO'), 'reject impossible stall');
}
echo "OK: database findings\n";

/** Three transport calls with two library back-off sleeps between them, optionally with a child. */
function retryCase(string $extra = '', int $extraNs = 0, int $retryNs = 4_000_000, string $packages = ''): string
{
    $case = 10_000_000 - 1_000_000 - 4_000_000 - $extraNs;
    $retries = $retryNs ? 2 : 0;
    return "T\t10000000\t0\t0\t0\t0\t0\t0\tTest.php\tSample\ttestRun\t\t\nX\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n" . RUNTIME_ROW
        . "G\tOutboundHttp\t3\t1000000\t1000000\tTest.php:4\t$packages\t0\t0\t$retries\t$retryNs\nG\tSleep\t2\t4000000\t4000000\n"
        . $extra . "G\tCase\t1\t$case\t10000000\n.\n";
}

$retried = findings(retryCase());
$http = $retried['outbound_http'][0];
expect($retried['sleep'][0]['pattern'] === 'http_retry' && $http['exposed_ns'] === 5_000_000 && $http['site'] === 'Test.php:4'
    && $http['retry_sleep_ns'] === 4_000_000 && $http['examples'][0]['retry_sleeps'] === 2, 'library back-off is an HTTP retry');
expect(str_contains($http['advice'], 'back-off') && str_contains($retried['sleep'][0]['advice'], 'failing request'), 'retry advice');
$child = findings(retryCase("G\tSpawn\t1\t1000\t1000\n", 1000))['sleep'][0];
expect($child['pattern'] === 'polling', 'a running child keeps the polling interpretation');
$deliberate = findings(retryCase(retryNs: 0))['sleep'][0];
expect($deliberate['pattern'] === 'fixed', 'sleeps outside library back-off are not retries');
$guzzle = findings(retryCase(packages: 'guzzlehttp/guzzle aws/aws-sdk-php'))['outbound_http'][0];
expect($guzzle['packages'] === ['guzzlehttp/guzzle', 'aws/aws-sdk-php'] && str_contains($guzzle['advice'], 'inside aws/aws-sdk-php'),
    'the client is the first package past the transport');
echo "OK: transport retry findings\n";

// Suite aggregation: many small cases at one site outrank one large case elsewhere.
$spread = str_repeat(sample(['Sleep' => [1, 15_000_000]], wall: 16_000_000, site: 'tests/Wait.php:3', packages: 'acme/poller'), 20);
$single = sample(['Sleep' => [1, 50_000_000]], wall: 51_000_000, site: 'tests/Once.php:9', file: 'Once.php');
$ranked = report($spread . $single, 10)['findings'];
expect(count($ranked) === 2 && $ranked[0]['site'] === 'tests/Wait.php:3' && $ranked[0]['packages'] === ['acme/poller']
    && $ranked[0]['cases'] === 20 && $ranked[0]['exposed_ns'] === 300_000_000 && count($ranked[0]['examples']) === 3
    && $ranked[1]['site'] === 'tests/Once.php:9' && $ranked[1]['cases'] === 1, 'suite total ranks the shared site first');
$small = findings(str_repeat(sample(['Sleep' => [1, 4_000_000]], wall: 5_000_000, site: 'tests/Wait.php:3'), 20), 10)['sleep'] ?? [];
expect(count($small) === 1 && $small[0]['exposed_ns'] === 80_000_000 && $small[0]['cases'] === 20,
    'cases each below min_ms add up across the suite');
expect(!isset(findings(sample(['Sleep' => [1, 4_000_000]], wall: 5_000_000), 10)['sleep']), 'one such case stays below min_ms');
echo "OK: suite aggregation\n";

// Level 1 measures framework layers; Level 2 only names causes. A typical Laravel case has no finding for its layers.
$laravel = sample(['AppRefresh' => [1, 2_000_000], 'RefreshDatabase' => [1, 1_000_000], 'EloquentModel' => [4, 1_000_000],
    'Factory' => [2, 1_000_000], 'Faker' => [10, 500_000], 'MockCreate' => [1, 500_000], 'Execute' => [3, 1_000_000]]);
$doc = report(str_repeat($laravel, 3));
$removed = ['kernel', 'eloquent', 'faker', 'mockery', 'prophecy', 'cake_orm', 'cake_fixtures', 'fixtures', 'factory', 'laravel_boot',
    'database_reset', 'gc', 'repeated_sql', 'hashing', 'factory_hash', 'wait_or_spawn', 'redis', 'crypto_kdf', 'mailer', 'blade', 'bus',
    'filesystem_scan', 'sql_lock_or_stall', 'body_repeated_reads', 'request_repeated_reads', 'factory_repeated_reads'];
expect(!isset($doc['signals']) && !array_intersect(array_column($doc['findings'], 'kind'), $removed), 'no layer-only findings');
expect(array_sum($doc['totals']['layers_ns']) === $doc['totals']['wall_ns'] && $doc['totals']['layers_ns']['faker'] === 1_500_000
    && $doc['frameworks'] === ['laravel'], 'layers still account for the case time');
foreach ($doc['findings'] as $f) {
    expect($f['kind'] === 'hotspot' && isset($f['top_files']), 'only layer hotspots for unexplained layers');
}
echo "OK: level separation\n";

// Vendor packages between the call and the first application frame.
$aws = findings(sample(['Sleep' => [1, 1000]], site: 'app/Jobs/Sync.php:12', packages: 'aws/aws-sdk-php laravel/framework'))['sleep'][0];
expect($aws['site'] === 'app/Jobs/Sync.php:12' && $aws['packages'] === ['aws/aws-sdk-php', 'laravel/framework']
    && str_contains($aws['advice'], 'inside aws/aws-sdk-php'), 'vendor packages and advice');
foreach (['aws', 'aws/sdk/php', 'aws//php', 'aws/aws-sdk-php  laravel/framework', ' aws/aws-sdk-php'] as $bad) {
    try {
        report(sample(['Sleep' => [1, 1000]], site: 'x.php:1', packages: $bad));
        throw new LogicException("Malformed package accepted: $bad");
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), 'package'), 'reject malformed package');
    }
}
echo "OK: vendor packages\n";

// Recipes follow the framework of the cases that contributed.
$hash = fn(string $event, string $packages, string $costs = "0\t0") => findings(sample([$event => [1, 2_000_000]],
    hash: "app/User.php:7\t$packages", costs: $costs))['password_hashing'][0];
$laravelHash = $hash('LaravelHash', 'laravel/framework');
$symfonyHash = $hash('Hasher', 'symfony/password-hasher');
// The framework's hasher is one setting for the suite: the site only tells its examples apart.
expect($laravelHash['scope'] === 'app' && !isset($laravelHash['site']) && !isset($laravelHash['packages'])
    && $laravelHash['examples'][0]['site'] === 'app/User.php:7' && $laravelHash['framework'] === 'laravel'
    && str_contains($laravelHash['advice'], 'BCRYPT_ROUNDS') && str_contains($laravelHash['advice'], 'If it is already set')
    && !str_contains($laravelHash['advice'], 'Observed') && !isset($laravelHash['max_cost']), 'Laravel hashing recipe');
expect($symfonyHash['framework'] === 'symfony' && str_contains($symfonyHash['advice'], 'security.yaml')
    && str_contains($symfonyHash['advice'], 'cost: 4') && !str_contains($symfonyHash['advice'], 'BCRYPT'), 'Symfony hashing recipe');
// Laravel's hasher also ships alone, as illuminate/hashing.
$component = $hash('LaravelHash', 'illuminate/hashing');
expect(str_contains($component['advice'], 'BCRYPT_ROUNDS') && !str_contains($component['advice'], 'runs at the site without'),
    'illuminate/hashing is the framework hasher');
// A direct password_hash() call gets none of the framework's test settings: the recipe points at the site.
foreach ([$hash('LaravelHash', ''), $hash('Hasher', '')] as $direct) {
    expect(str_starts_with($direct['advice'], "password_hash() runs at the site without the framework's hasher")
        && !str_contains($direct['advice'], 'BCRYPT_ROUNDS') && !str_contains($direct['advice'], 'security.yaml'), 'direct hashing recipe');
}
// Many call sites of one framework hasher make one finding per scope, which explains the whole hasher layer.
$through = static fn(string $site, string $packages, string $file, string $scope = 'app', string $costs = "0\t0"): string
    => sample([$scope === 'app' ? 'LaravelHash' : 'FactoryBcrypt' => [1, 20_000_000]], wall: 25_000_000, file: $file,
        hash: $scope === 'app' ? "$site\t$packages" : "\t", costs: $costs);
$sites = '';
foreach (range(1, 5) as $i) {
    $sites .= $through("app/Service$i.php:$i", 'laravel/framework', "tests/S{$i}Test.php", costs: $i === 3 ? "12\t0" : "10\t0");
}
$suite = report($sites);
$grouped = array_values(array_filter($suite['findings'], static fn(array $f): bool => $f['kind'] === 'password_hashing'));
expect(count($grouped) === 1 && $grouped[0]['cases'] === 5 && $grouped[0]['files'] === 5 && $grouped[0]['exposed_ns'] === 100_000_000
    && !isset($grouped[0]['site']) && $grouped[0]['max_cost'] === 12 && count($grouped[0]['examples']) === 3
    && array_filter(array_column($grouped[0]['examples'], 'site'), static fn(string $x): bool => (bool) preg_match('~^app/Service\d\.php:\d$~', $x))
        === array_column($grouped[0]['examples'], 'site')
    && !in_array('hasher', array_column(found($suite, 'hotspot'), 'layer'), true) && $suite['findings'][0]['kind'] === 'password_hashing',
    'framework hashing grouped by scope');
expect(str_starts_with($grouped[0]['advice'], 'Observed bcrypt cost 12 in tests (cost 4 is ~256x faster). Use the lowest hashing cost'),
    'observed cost in the recipe');
// The hasher package anywhere on the path counts, as does a call with no application caller.
$mixed = findings($through('app/A.php:1', 'laravel/framework', 'tests/ATest.php') . $through('app/B.php:2', 'acme/auth laravel/framework', 'tests/BTest.php')
    . $through('', 'symfony/password-hasher', 'tests/CTest.php'))['password_hashing'];
expect(count($mixed) === 1 && $mixed[0]['cases'] === 3, 'any framework hasher on the path groups');
// Direct password_hash() calls are fixed where they are made: one finding per site.
$direct = findings($through('app/A.php:1', '', 'tests/ATest.php') . $through('app/A.php:1', '', 'tests/BTest.php')
    . $through('app/B.php:2', 'acme/crypto', 'tests/CTest.php'))['password_hashing'];
usort($direct, static fn(array $a, array $b): int => $a['site'] <=> $b['site']);
expect(count($direct) === 2 && $direct[0]['site'] === 'app/A.php:1' && $direct[0]['cases'] === 2 && !isset($direct[0]['examples'][0]['site'])
    && $direct[1]['packages'] === ['acme/crypto'], 'direct hashing keeps its site');
// Factory and application hashing stay apart.
$scopes = findings($through('app/A.php:1', 'laravel/framework', 'tests/ATest.php') . $through('', '', 'tests/BTest.php', 'factory'))['password_hashing'];
$scopeNames = array_column($scopes, 'scope');
sort($scopeNames);
expect($scopeNames === ['app', 'factory'], 'scopes stay apart');
// The work factor: the highest across cases, the lowest cost already reached, and Argon2's time cost.
$lowest = $hash('LaravelHash', 'laravel/framework', "4\t0");
expect($lowest['max_cost'] === 4 && str_starts_with($lowest['advice'], 'Observed bcrypt cost 4 in tests. That is already the lowest')
    && !str_contains($lowest['advice'], 'BCRYPT_ROUNDS') && !str_contains($lowest['advice'], '~'), 'lowest bcrypt cost');
$argon = $hash('Hasher', 'symfony/password-hasher', "0\t3");
expect($argon['max_time_cost'] === 3 && !isset($argon['max_cost']) && !str_contains($argon['advice'], 'bcrypt cost')
    && str_starts_with($argon['advice'], 'Observed Argon2 time_cost 3 in tests. Use the lowest hashing cost'), 'Argon2 time cost');
$directCost = $hash('LaravelHash', '', "13\t0");
expect(str_starts_with($directCost['advice'], 'Observed bcrypt cost 13 in tests (cost 4 is ~512x faster). password_hash() runs'),
    'observed cost at a direct site');
foreach (["3\t0", "32\t0", "x\t0", "4\t"] as $bad) {
    try {
        report(sample(['Bcrypt' => [1, 1000]], costs: $bad));
        throw new LogicException("Invalid hashing cost accepted: $bad");
    } catch (RuntimeException) {
    }
}
$factories = "F\t2\t2\t3\t600\t500\t0\nC\tRootFactory\t2\t0\t600\t0\t500\nC\tChildFactory\t0\t2\t400\t400\t0\n";
$cascade = fn(string $event) => findings(sample([$event => [4, 600]], RUNTIME_ROW . $factories))['factory_cascade'][0];
// The root is the class whose builds built others, not a heavier flat build beside it.
$flat = "F\t3\t2\t3\t900\t400\t0\nC\tReportFactory\t1\t0\t500\t0\t0\nC\tOrderFactory\t2\t0\t400\t0\t400\n"
    . "C\tLineFactory\t0\t2\t300\t300\t0\n";
$rooted = findings(sample(['Factory' => [5, 900]], RUNTIME_ROW . $flat))['factory_cascade'][0];
expect($rooted['factory'] === 'OrderFactory' && !array_filter($rooted['examples'][0]['by_class'], static fn(array $c): bool => isset($c['cascade_ns'])),
    'a cascade roots at the factory with children');
$laravelCascade = $cascade('Factory');
$foundryCascade = $cascade('Foundry');
expect($laravelCascade['factory'] === 'RootFactory' && str_contains($laravelCascade['advice'], 'for()')
    && str_contains($laravelCascade['advice'], 'recycle()'), 'Laravel cascade recipe');
expect($foundryCascade['framework'] === 'foundry' && str_contains($foundryCascade['advice'], 'Story')
    && !str_contains($foundryCascade['advice'], 'recycle()'), 'Foundry cascade recipe');
/** A case whose body repeats one SELECT $count times, with $ns of PDO time. */
$reads = fn(string $orm, int $count = 6, int $ns = 500, float $min = 0.0) => findings(sample([$orm => [1, 100], 'Execute' => [$count, $ns]],
    RUNTIME_ROW . "R\tbody\t$count\t$count\t$ns\ttests/ReadTest.php:8\t\n", peak: $count), $min)['repeated_reads'][0] ?? null;
$eloquent = $reads('EloquentModel');
$doctrine = $reads('Read');
expect($eloquent['scope'] === 'body' && $eloquent['framework'] === 'laravel' && str_contains($eloquent['advice'], 'with()')
    && !str_contains($eloquent['advice'], 'JOIN FETCH'), 'Eloquent reads recipe');
expect($doctrine['framework'] === 'doctrine' && str_contains($doctrine['advice'], 'If it loads an association'), 'Doctrine reads recipe');
expect(str_contains($doctrine['advice'], 'nothing changes the result in between'), 'a repeated read can wait for a write');
expect(!str_contains($doctrine['advice'], 'identical') && str_contains($doctrine['advice'], 'maybe with different values'),
    'statements match by text, never by the values they bind');
// Group loops by file: a batch producing many rows with one build is not a loop.
$loop = static fn(string $event, int $top, string $file = 'Test.php', int $ns = 2_000_000): string
    => sample([$event => [$top, $ns]], RUNTIME_ROW . "F\t$top\t0\t1\t$ns\t0\t0\n", file: $file);
$laravelLoop = findings($loop('Factory', 20))['factory_loop'] ?? [];
expect(count($laravelLoop) === 1 && $laravelLoop[0]['file'] === 'Test.php' && $laravelLoop[0]['framework'] === 'laravel'
    && $laravelLoop[0]['calls'] === 20 && $laravelLoop[0]['max_builds'] === 20 && $laravelLoop[0]['exposed_ns'] === 2_000_000
    && str_contains($laravelLoop[0]['advice'], 'up to 20 separate factory builds') && str_contains($laravelLoop[0]['advice'], '->raw()')
    && str_contains($laravelLoop[0]['advice'], 'make() or raw()') && str_contains($laravelLoop[0]['advice'], 'no model events')
    && str_contains($laravelLoop[0]['advice'], 'if the test persists rows')
    && !isset(findings($loop('Factory', 20))['factory_cascade']), 'Laravel factory loop recipe');
$hashed = findings(sample(['Factory' => [20, 200_000], 'FactoryBcrypt' => [20, 2_000_000]],
    RUNTIME_ROW . "F\t20\t0\t1\t2200000\t0\t0\n"));
expect(str_contains($hashed['factory_loop'][0]['advice'], 'Check password_hashing first')
    && !str_contains($laravelLoop[0]['advice'], 'password_hashing'), 'flag possible overlap only when factories hash passwords');
$hidden = findings($loop('Factory', 20) . sample(['FactoryBcrypt' => [1, 100_000]]), 1);
expect(!isset($hidden['password_hashing']) && !str_contains($hidden['factory_loop'][0]['advice'], 'password_hashing'),
    'do not refer to a factory hashing finding below the threshold');
$otherHash = sample(['FactoryBcrypt' => [1, 100_000]], file: 'Other.php');
foreach ([0, 1] as $min) {
    $unrelated = findings($loop('Factory', 20) . $otherHash, $min);
    expect(!str_contains($unrelated['factory_loop'][0]['advice'], 'password_hashing'), 'no pointer to unrelated or hidden hashing');
}
$foundryLoop = findings($loop('Foundry', 30))['factory_loop'][0] ?? [];
expect(($foundryLoop['framework'] ?? null) === 'foundry' && str_contains($foundryLoop['advice'], 'flush_after()')
    && !str_contains($foundryLoop['advice'], 'raw()'), 'Foundry factory loop recipe');
expect(!isset(findings($loop('Factory', Dawdle\FACTORY_LOOP_BUILDS - 1))['factory_loop']), 'fewer builds are not a loop');
$nestedOnce = sample(['Factory' => [26, 2_000_000]], RUNTIME_ROW . "F\t25\t1\t2\t2000000\t100000\t0\n"
    . "C\tRootFactory\t25\t0\t2000000\t0\t100000\nC\tChildFactory\t0\t1\t100000\t100000\t0\n");
$mixed = findings($nestedOnce)['factory_loop'][0];
expect($mixed['calls'] === 24 && $mixed['exposed_ns'] === 1_900_000, 'exclude a lone cascading root and its time');
expect(!isset(findings($loop('Factory', 100), 3)['factory_loop']), 'fast loops still need the suite time threshold');
$byFile = findings($loop('Factory', 20) . $loop('Factory', 40, ns: 3_000_000) . $loop('Factory', 25, 'Other.php'))['factory_loop'] ?? [];
$same = array_column($byFile, null, 'file')['Test.php'] ?? [];
expect(count($byFile) === 2 && $same['cases'] === 2 && $same['calls'] === 60 && $same['max_builds'] === 40
    && $same['exposed_ns'] === 5_000_000 && $same['examples'][0]['max_builds'] === 40, 'factory loops add up by file');
echo "OK: framework recipes\n";

// N+1 queries are cheap on a local database: the count reports them, not the time.
$counted = $reads('EloquentModel', 16, 300_000, 10);
expect($counted !== null && $counted['peak_select_count'] === 16 && $counted['site'] === 'tests/ReadTest.php:8'
    && $counted['exposed_ns'] === 300_000, 'many identical SELECTs whatever their time');
expect($reads('EloquentModel', 6, 300_000, 10) === null, 'few fast identical SELECTs stay below min_ms');
// One site, two cases: the most expensive example need not have the most SELECTs.
$expensive = sample(['Read' => [1, 100], 'Execute' => [6, 3000]], RUNTIME_ROW . "R\tbody\t6\t6\t3000\tRead.php:8\t\n", peak: 6, method: 'expensive');
$frequent = sample(['Read' => [1, 100], 'Execute' => [12, 500], 'Sleep' => [3, 5000]],
    RUNTIME_ROW . "R\tbody\t12\t12\t500\tRead.php:8\t\n", peak: 12, method: 'frequent');
$body = findings($expensive . $frequent)['repeated_reads'][0];
expect($body['polling_cases'] === 1 && str_contains($body['advice'], 'state change') && !str_contains($body['advice'], 'JOIN FETCH'),
    'a polling case keeps the advice cautious');
expect($body['peak_select_count'] === 12 && $body['examples'][0]['method'] === 'expensive'
    && $body['examples'][0]['peak_select_count'] === 6, 'the example stays ranked by time beside the peak count');
expect(str_contains(findings($expensive . sample(['Sleep' => [3, 5000]]))['repeated_reads'][0]['advice'], 'JOIN FETCH'),
    'polling in another case is unrelated');
echo "OK: count-based repeated reads\n";

// A layer with most of the time and no explanation is named as such, never given a cause.
$sleepy = sample(['Sleep' => [1, 4_000_000]]);
$unexplained = report($sleepy);
$layers = array_column(array_filter($unexplained['findings'], static fn($f) => isset($f['top_files'])), null, 'layer');
expect(array_keys($layers) === ['other'] && $layers['other']['exposed_ns'] === 6_000_000
    && $layers['other']['top_files'] === [['file' => 'Test.php', 'layer_ns' => 6_000_000, 'tests' => 1]]
    && !isset($layers['other']['cases'], $layers['other']['examples'])
    && str_starts_with($layers['other']['advice'], 'No specific cause found.'), 'unexplained layer hotspot, explained sleep');
expect(!report($sleepy, 6.001)['findings'] && array_column(report($sleepy, 4.001)['findings'], 'layer') === ['other'],
    'hotspots respect min_ms');
echo "OK: hotspot honesty\n";

// exit() inside a case ends the process early: the trace reaches its footer but is not complete.
$fp = fopen('php://memory', 'w+');
fwrite($fp, sample() . "I\taborted\tTest.php\ttestExit\nEND\n");
rewind($fp);
$aborted = Dawdle\readTrace($fp, $complete);
expect($complete === false && $aborted['totals']['tests'] === 1 && $aborted['excluded'][0]['reason'] === 'aborted', 'exit() is incomplete');
$fp = fopen('php://memory', 'w+');
fwrite($fp, sample() . "I\tfiber\tTest.php\ttestFiber\nEND\n");
rewind($fp);
Dawdle\readTrace($fp, $complete);
expect($complete === true, 'other exclusions keep the process complete');
echo "OK: aborted process\n";

// Kinds count against every layer they can explain, so no "no cause found" hotspot sits beside them.
$layerOf = static fn(array $doc): array => array_column(array_filter($doc['findings'], static fn($f) => isset($f['top_files'])), 'layer');
$bigFactories = "F\t2\t2\t3\t5000000\t5000000\t0\nC\tRootFactory\t2\t0\t5000000\t0\t5000000\nC\tChildFactory\t0\t2\t4000000\t4000000\t0\n";
$foundry = sample(['Foundry' => [4, 5_000_000]], RUNTIME_ROW . $bigFactories);
$doc = report($foundry);
expect(in_array('factory_cascade', array_column($doc['findings'], 'kind'), true) && !in_array('foundry', $layerOf($doc), true),
    'Foundry cascade explains the foundry layer');
$doc = report(sample(['Foundry' => [4, 5_000_000]]));
expect(in_array('foundry', $layerOf($doc), true), 'control: Foundry time without a cascade is a hotspot');
$churn = report(sample(['AppRefresh' => [5, 5_000_000]]));
expect(isset(findings(sample(['AppRefresh' => [5, 5_000_000]]))['kernel_reboot_churn']) && !in_array('laravel_app', $layerOf($churn), true),
    'Laravel reboot churn explains laravel_app');
// Each S row times the whole scan: 0.6 ms visiting entities, 0.4 ms in the scan's own loop and inserts.
$flushScans = static function (callable $visits): string {
    $rows = '';
    for ($i = 1; $i <= 16; ++$i) {
        $rows .= sprintf("S\t%d\t%d\t1000000\n", $visits($i), $visits($i - 1));
    }
    return sample(['Managed' => [array_sum(array_map($visits, range(1, 16))), 9_600_000], 'Scan' => [16, 4_800_000],
        'Insert' => [16, 1_600_000]], RUNTIME_ROW . $rows, wall: 17_000_000);
};
$doc = report($flushScans(static fn(int $i): int => 20 * $i));
$growth = found($doc, 'growing_managed_set');
expect(count($growth) === 1 && $growth[0]['exposed_ns'] === 16_000_000 && !$layerOf($doc),
    'a growing set explains its whole scans, managed and scan_other');
// A large set rescanned without growing: every scan after the first one revisits it.
$doc = report($flushScans(static fn(int $i): int => $i ? 250 : 0));
$heavy = found($doc, 'heavy_identity_map');
expect(!found($doc, 'growing_managed_set') && count($heavy) === 1 && $heavy[0]['exposed_ns'] === 15_000_000 && !$layerOf($doc),
    'a heavy identity map explains its whole scans, managed and scan_other');
$doc = report($flushScans(static fn(int $i): int => $i ? 170 : 0));
expect(!found($doc, 'growing_managed_set') && in_array('scan_other', $layerOf($doc), true),
    'control: scan_other without growth is a hotspot');
echo "OK: kinds explain several layers\n";

// Sleep and HTTP advice names the package to configure, and fakes the framework clock.
$sleepAdvice = fn(string $packages, string $events = 'Sleep') => findings(sample([$events => [1, 1000]], site: 'app/Job.php:3',
    packages: $packages))['sleep'][0]['advice'];
$both = $sleepAdvice('guzzlehttp/guzzle aws/aws-sdk-php');
expect(str_contains($both, 'inside aws/aws-sdk-php') && !str_contains($both, 'guzzle'), 'fixed sleep names the client, not the transport');
expect(str_contains($sleepAdvice('laravel/framework'), 'Sleep::fake()'), 'Laravel Sleep recipe');
expect(str_contains($sleepAdvice('symfony/clock'), 'MockClock'), 'Symfony clock recipe');
expect(!str_contains($sleepAdvice('acme/poller'), 'fake'), 'other packages get no clock recipe');
$http = fn(string $packages) => findings(retryCase(packages: $packages))['outbound_http'][0]['advice'];
expect(str_contains($http('guzzlehttp/guzzle aws/aws-sdk-php'), 'aws/aws-sdk-php'), 'HTTP advice names the client');
expect(str_contains($http('guzzlehttp/psr7'), 'MockHandler'), 'transport only: Guzzle mock handler');
$retry = findings(str_replace("testRun\t\t\n", "testRun\tTest.php:4\tguzzlehttp/guzzle aws/aws-sdk-php\n",
    retryCase(packages: 'guzzlehttp/guzzle aws/aws-sdk-php')))['sleep'][0]['advice'];
expect(str_contains($retry, 'inside aws/aws-sdk-php'), 'retry advice names the client');
echo "OK: package advice\n";

// Doctrine alone has no DAMA bundle to recommend.
$resetAdvice = fn(string $event) => findings(sample([$event => [1, 100], 'Direct' => [1, 500]], RUNTIME_ROW . "D\t500\t0\t0\t0\t1\t500\t0\t\t\t\t\n"))['destructive_db_reset'][0]['advice'];
$doctrineOnly = $resetAdvice('Flush');
expect(str_contains($doctrineOnly, 'beginTransaction()') && str_contains($doctrineOnly, 'rollBack()')
    && !str_contains($doctrineOnly, 'dama'), 'Doctrine-only reset recipe');
expect(str_contains($resetAdvice('Kernel'), 'dama/doctrine-test-bundle'), 'Symfony reset recipe');
echo "OK: reset recipes\n";

// Findings rank by the time each adds to the others: a layer hotspot by the part no finding explains,
// a call by the part that is not sleep already reported on its own.
$ranks = static fn(array $doc): array => array_map(static fn(array $f): string => $f['kind'] . (isset($f['layer']) ? " {$f['layer']}" : ''),
    $doc['findings']);
$unexplained = report(sample(['Sleep' => [1, 1_000_000]], wall: 100_000_000, site: 'tests/A.php:1')
    . sample(['Sleep' => [1, 2_000_000]], wall: 100_000_000, site: 'tests/B.php:1', file: 'B.php'))['findings'];
expect(isset($unexplained[0]['top_files']) && $unexplained[1]['site'] === 'tests/B.php:1' && $unexplained[2]['site'] === 'tests/A.php:1',
    'an unexplained layer outranks smaller located findings');
$partly = report(sample(['Execute' => [10, 60_000_000], 'Sleep' => [1, 40_000_000]],
    RUNTIME_ROW . "R\tbody\t10\t10\t25000000\ttests/ReadTest.php:8\t\n", wall: 100_000_000, site: 'tests/Wait.php:3', peak: 10));
expect($ranks($partly) === ['sleep', 'hotspot pdo', 'repeated_reads'] && $partly['findings'][1]['exposed_ns'] === 60_000_000,
    'a layer hotspot weighs only what its findings leave unexplained');
/** One case whose only work is a boundary call; $nested of it is sleep. */
function boundaryCase(string $event, int $ns, int $nested = 0, string $framework = ''): string
{
    $rows = "G\t$event\t1\t" . ($ns - $nested) . "\t$ns\tapp/Observers/UserObserver.php:30\tlaravel/framework\t$nested\n"
        . ($nested ? "G\tSleep\t1\t$nested\t$nested\n" : '') . ($framework ? "G\t$framework\t1\t100\t100\nG\tExecute\t1\t100\t100\n" : '');
    $self = 10_000_000 - $ns - ($framework ? 200 : 0);
    return "T\t10000000\t0\t0\t0\t0\t0\t0\tTest.php\tSample\ttestRun\tapp/Jobs/Retry.php:9\t\nX\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n"
        . RUNTIME_ROW . $rows . "G\tCase\t1\t$self\t10000000\n.\n";
}
$bus = report(boundaryCase('Bus', 9_000_000, 8_000_000));
expect($ranks($bus)[0] === 'sleep' && str_starts_with(found($bus, 'hotspot')[0]['advice'], 'Mostly sleep inside these calls'),
    'sleep inside a job ranks the sleep first');
$sleepySetup = sample(['Setup' => [1, 2_000_000], 'Sleep' => [1, 6_000_000]], RUNTIME_ROW . "A\t0\t0\t0\t1\t8000000\t6000000\n", 8_000_000);
$waiting = report(str_repeat($sleepySetup, 3));
$world = found($waiting, 'repeated_fixture_world')[0];
expect($ranks($waiting)[0] === 'sleep' && $world['exposed_ns'] === 24_000_000 && $world['nested_sleep_ns'] === 18_000_000
    && str_starts_with($world['advice'], 'Mostly sleep inside this setup: see the sleep finding.'), 'a sleeping setup ranks after its sleep');
expect($waiting['totals']['layers_ns']['setup'] === 6_000_000 && !in_array('setup', array_column($waiting['findings'], 'layer'), true),
    'a fixture world explains its setup layers');
echo "OK: finding order\n";

// Recipes check what the run already shows before suggesting a change.
$fixtureTrace = static fn(int $cases): string => "W\t5\n" . str_repeat($fixture(7_000_000, 'Isolated'), $cases) . "END\n";
$isolatedSpool = sys_get_temp_dir() . '/dawdle-isolated-' . getmypid();
mkdir($isolatedSpool, 0700);
try {
    foreach ([1, 2, 3] as $process) {
        file_put_contents("$isolatedSpool/$process-0.trace", $fixtureTrace(1));
    }
    $isolated = found(Dawdle\readSpool($isolatedSpool, 0.0, serial: false), 'repeated_fixture_world')[0];
    expect($isolated['cases'] === 3 && $isolated['processes'] === 3 && str_contains($isolated['advice'], 'each in its own process')
        && !str_contains($isolated['advice'], 'seed') && !str_contains($isolated['advice'], 'setUpBeforeClass'),
        'no build-once recipe across isolated processes');
    array_map('unlink', glob("$isolatedSpool/*") ?: []);
    file_put_contents("$isolatedSpool/1-0.trace", $fixtureTrace(3));
    $shared = found(Dawdle\readSpool($isolatedSpool, 0.0, serial: false), 'repeated_fixture_world')[0];
    expect($shared['processes'] === 1 && str_contains($shared['advice'], 'setUpBeforeClass()'), 'control: one process can build it once');
} finally {
    array_map('unlink', glob("$isolatedSpool/*") ?: []);
    rmdir($isolatedSpool);
}
$schema = static fn(int $body, string $events = 'Kernel', string $packages = '', int $ddl = 1, int $truncates = 0)
    => findings(sample([$events => [1, 100], 'Direct' => [max(1, $ddl + $truncates), 500]],
    RUNTIME_ROW . "D\t0\t0\t0\t$ddl\t$truncates\t500\t$body\t\t\tsrc/Schema.php:3\t$packages\n"))['destructive_db_reset'][0];
$product = $schema(500);
expect($product['scope'] === 'body' && str_contains($product['advice'], 'The test body changes the schema')
    && !str_contains($product['advice'], 'dama'), 'schema changes in the test body are not a reset recipe');
// A transaction can stand in for TRUNCATE, never for CREATE, ALTER or DROP, which MySQL and MariaDB commit at.
$ddl = $schema(0);
expect($ddl['scope'] === 'setup' && $ddl['ddl_ops'] === 1 && $ddl['truncate_ops'] === 0 && str_contains($ddl['advice'], 'cannot stand in')
    && str_contains($ddl['advice'], 'Create the schema once') && !str_contains($ddl['advice'], 'dama'), 'no DAMA recipe over schema changes');
expect(str_contains($schema(0, packages: 'dama/doctrine-test-bundle doctrine/dbal')['advice'], 'ending the transaction dama'),
    'schema changes under DAMA commit its transaction');
expect(str_contains($schema(0, 'AppRefresh')['advice'], 'RefreshDatabase does both')
    && str_contains($schema(0, 'AppRefresh')['advice'], 'cannot stand in'), 'Laravel schema changes in setUp');
$truncated = $schema(0, ddl: 0, truncates: 1);
expect($truncated['truncate_ops'] === 1 && str_contains($truncated['advice'], 'dama/doctrine-test-bundle does it')
    && str_contains($truncated['advice'], 'keep TRUNCATE out') && !str_contains($truncated['advice'], 'cannot stand in'),
    'truncation alone can become a rollback');
expect(str_contains($schema(0, packages: 'dama/doctrine-test-bundle doctrine/dbal', ddl: 0, truncates: 1)['advice'], 'already rolls back'),
    'no DAMA recipe for truncation that went through it');
expect(str_contains($schema(0, ddl: 1, truncates: 1)['advice'], 'cannot stand in'), 'schema changes decide a mixed reset');
$layerAdvice = static fn(string $layer, array $events): string
    => array_column(report(sample($events + ['Execute' => [1, 1000]]))['findings'], 'advice', 'layer')[$layer];
// One build is a cold cache; repeated builds are invalidation, which warming the cache does not fix.
$cold = $layerAdvice('kernel', ['Compile' => [2, 4_000_000], 'BuildContainer' => [1, 2_000_000], 'Kernel' => [1, 3_000_000]]);
$rebuilt = $layerAdvice('kernel', ['Compile' => [80, 4_000_000], 'BuildContainer' => [40, 2_000_000], 'Kernel' => [40, 3_000_000]]);
$bare = $layerAdvice('kernel', ['Compile' => [3, 6_000_000], 'Kernel' => [1, 3_000_000]]);
$booted = $layerAdvice('kernel', ['Kernel' => [1, 9_000_000]]);
expect(str_contains($cold, 'built the kernel container once during the cases (0.006 s)') && str_contains($cold, 'cache:warmup --env=test')
    && !str_contains($cold, 'invalidated'), 'one build: a cold cache');
expect(str_contains($rebuilt, 'built the kernel container 40 times during the cases (0.006 s)') && str_contains($rebuilt, 'invalidated')
    && str_contains($rebuilt, 'cache:warmup does not stop that') && str_contains($rebuilt, 'kernel.debug')
    && str_contains($rebuilt, 'kernel.cache_dir') && !str_contains($rebuilt, 'Warm it'), 'repeated builds: invalidation');
expect(str_contains($bare, 'no kernel container build') && !str_contains($bare, 'cache:warmup'), 'containers compiled by tests');
expect(!str_contains($booted, 'cache:warmup') && str_contains($booted, 'no container compiled'), 'kernel hint follows compilation');
// The caching traits are recommended only for what is seen loading from files after a process's first boot.
$boot = static fn(array $reloads): string => $layerAdvice('laravel_app', ['AppRefresh' => [4, 4_000_000], 'AppBootstrap' => [4, 2_000_000]]
    + $reloads);
$both = $boot(['ConfigReload' => [3, 1_000_000], 'RouteReload' => [3, 2_000_000]]);
$routes = $boot(['RouteReload' => [3, 2_000_000]]);
$cached = $boot([]);
expect(str_contains($both, 'loads config and routes from files again at later boots (0.003 s)')
    && str_contains($both, 'WithCachedConfig and WithCachedRoutes testing traits load config and routes'), 'Laravel reloads config and routes');
expect(str_contains($routes, 'loads routes from files again') && str_contains($routes, 'the WithCachedRoutes testing trait loads routes')
    && !str_contains($routes, 'WithCachedConfig'), 'only the missing cache');
expect(!str_contains($cached, 'WithCached') && str_contains($cached, 'service providers do in register() and boot()'),
    'no caching trait once config and routes are cached');
expect(str_contains($layerAdvice('database_reset', ['MigrateFresh' => [2, 8_000_000]]), 'rebuilt the database 2 time(s) with migrate:fresh'),
    'database reset hint counts the rebuilds');
$boundary = static fn(string $event, string $framework = 'AppRefresh') => found(report(boundaryCase($event, 5_000_000,
    framework: $framework)), 'hotspot')[0]['advice'];
expect(str_contains($boundary('Bus'), 'only suits tests that do not check what the job does'), 'no blanket Bus::fake()');
expect(!str_contains($boundary('Blade'), 'cache'), 'no view cache claim without evidence');
expect(str_contains($boundary('Mailer', 'Kernel'), 'with a null transport already set'), 'mail transport may already be null');
echo "OK: recipes in context\n";

// A cascade that mostly flushes weighs only the rest, and its recipe is the flush, not the object graph.
$flushes = "F\t2\t2\t3\t5000000\t5000000\t4000000\nC\tRootFactory\t2\t0\t5000000\t0\t5000000\nC\tChildFactory\t0\t2\t4000000\t4000000\t0\nS\t100\t90\t4000000\n";
$scanned = found(report(sample(['Foundry' => [4, 1_000_000], 'Managed' => [100, 4_000_000]], RUNTIME_ROW . $flushes)), 'factory_cascade')[0];
expect($scanned['exposed_ns'] === 5_000_000 && $scanned['nested_scan_ns'] === 4_000_000 && Dawdle\weight($scanned, []) === 1_000_000
    && str_starts_with($scanned['advice'], 'Most of this time is Doctrine flush scans') && str_contains($scanned['advice'], 'flush_after()')
    && !str_contains($scanned['advice'], 'Story'), 'flush scans inside a cascade');
expect(str_contains($foundryCascade['advice'], 'Story') && $foundryCascade['nested_scan_ns'] === 0, 'control: a cascade without flushes');
try {
    report(sample(['Foundry' => [4, 1_000_000], 'Managed' => [100, 4_000_000]],
        RUNTIME_ROW . str_replace("\t4000000\nC\tRoot", "\t4000001\nC\tRoot", $flushes)));
    throw new LogicException('Flush scans beyond the cascade accepted');
} catch (RuntimeException $error) {
    expect(str_contains($error->getMessage(), 'factory'), 'reject flush scans beyond the cascade');
}

// Waiting for children lasts as long as they run: a shorter interval or a fake clock is not the fix.
$children = findings(sample(['Sleep' => [5, 5_000_000], 'Spawn' => [3, 100]]))['sleep'][0];
expect($children['pattern'] === 'polling' && $children['spawns_in_case'] === 3 && str_contains($children['advice'], 'up to 3 child processes')
    && !str_contains($children['advice'], 'interval') && !str_contains($children['advice'], 'clock'), 'polling for child processes');
expect(str_contains($poll['advice'], 'shorten the interval'), 'control: polling without children');

// Recipes never make a test pass without checking: debug data some test may read, data that escapes a rollback.
$dbal = found(report(sample(['DoctrineDebug' => [3, 1000]])), 'profiler_in_test')[0]['advice'];
expect(preg_match("~getCollector\\('db'\\).*profiling off~s", $dbal) === 1,
    'check the db collector before turning DBAL profiling off');
$logger = findings(sample(['DoctrineLogger' => [1, 100]]))['profiler_in_test'][0]['advice'];
$both = findings(sample(['DoctrineLogger' => [1, 200], 'DoctrineDebug' => [1, 200]]))['profiler_in_test'][0]['advice'];
expect(str_contains($dbal, 'doctrine.dbal.profiling: false') && !str_contains($dbal, 'logging'), 'debug only collects profiles');
expect(str_contains($logger, 'doctrine.dbal.logging: false') && !str_contains($logger, 'profiling')
    && !str_contains($logger, 'getCollector'), 'logger only logs');
expect(str_contains($both, 'doctrine.dbal.logging: false') && str_contains($both, 'doctrine.dbal.profiling: false')
    && str_contains($both, "getCollector('db')"), 'both middlewares');
$profiled = sample(['SymfonyProfiler' => [6, 2_000_000]]);
expect(report($profiled . $debug . sample(), 10)['totals']['symfony_profiler_cases'] === 2,
    'profiler coverage counts each valid case once even without any exported finding');
$selective = findings($profiled . sample() . sample())['profiler_in_test'][0]['advice'];
expect(str_contains($selective, 'enableProfiler()') && !str_contains($selective, 'collect: false'), 'count cases, not profiler calls');
$widespread = findings($profiled . $debug . sample(), 1)['profiler_in_test'][0]['advice'];
expect(str_contains($widespread, 'collect: false'), 'count profiler cases even across collector groups below the threshold');
$scan = ['kind' => 'hotspot', 'layer' => 'filesystem_scan', 'packages' => ['symfony/config'], 'framework' => 'symfony', 'exposed_ns' => 500];
$vendor = Dawdle\advice($scan, []);
expect(str_contains($vendor, 'cache') && !str_contains($vendor, 'once per suite')
    && str_contains(Dawdle\advice($scan + ['site' => 'App.php:1'], []), 'once per suite'), 'framework vs application scan');
$world = static fn(string $event): string => found(report(str_repeat(sample(['Setup' => [1, 7_000_000], $event => [1, 100]],
    RUNTIME_ROW . "A\t0\t0\t0\t1\t7000000\t0\n", 7_000_000), 3)), 'repeated_fixture_world')[0]['advice'];
foreach (['Foundry' => 'global_state', 'Kernel' => 'test bootstrap'] as $event => $keep) {
    $advice = $world($event);
    expect(str_contains($advice, 'with dama/doctrine-test-bundle, ') && str_contains($advice, $keep)
        && str_contains($advice, 'escapes its rollback') && !str_contains($advice, 'build it once in setUpBeforeClass()'),
        "$event: build once without escaping the DAMA rollback");
}
echo "OK: safe recipes\n";

// The summary leads and the per-file metrics close the report, for readers that stop early.
$keys = array_keys(report(sample(['Sleep' => [1, 1000]])));
expect($keys === ['frameworks', 'database_drivers', 'totals', 'excluded', 'findings', 'slowest', 'files'], 'excluded and findings right after totals');
echo "OK: report order\n";

// What findings explain of a layer: each finding's own time, shared by its layers, never more than a layer holds.
$world = ['kind' => 'repeated_fixture_world', 'exposed_ns' => 320_000_000_000, 'nested_sleep_ns' => 315_000_000_000];
$layers = ['sleep' => 315_000_000_000, 'pdo' => 40_000_000_000, 'eloquent' => 10_000_000_000, 'setup' => 0, 'other' => 5_000_000_000];
expect(Dawdle\explained([$world], $layers) === ['pdo' => 4_000_000_000, 'eloquent' => 1_000_000_000],
    'a setup that mostly sleeps explains only its own time');
$totals = ['wall_ns' => array_sum($layers), 'layers_ns' => $layers];
$files = ['tests/A.php' => ['layers_ns' => $layers, 'tests' => 1]];
expect(array_column(Dawdle\hotspots($totals, $files, Dawdle\explained([$world], $layers), 0.0), 'layer') === ['sleep', 'pdo'],
    'the sleep inside a setup does not hide the pdo layer');
$shared = ['kind' => 'repeated_fixture_world', 'exposed_ns' => 6_000_000_000];
expect(Dawdle\explained([$shared], ['setup' => 1_000_000_000, 'factory' => 2_000_000_000, 'pdo' => 3_000_000_000, 'eloquent' => 0])
    === ['setup' => 1_000_000_000, 'factory' => 2_000_000_000, 'pdo' => 3_000_000_000], 'a setup on several layers counts once');
// A setup's time is shared by its own file's layers, not diluted by other files' test bodies.
$world = ['kind' => 'repeated_fixture_world', 'file' => 'tests/A.php', 'exposed_ns' => 30_000_000_000];
$suite = ['factory' => 12_000_000_000, 'eloquent' => 8_000_000_000, 'pdo' => 50_000_000_000];
$byFile = ['tests/A.php' => ['layers_ns' => ['factory' => 12_000_000_000, 'eloquent' => 8_000_000_000, 'pdo' => 10_000_000_000]],
    'tests/B.php' => ['layers_ns' => ['pdo' => 40_000_000_000]]];
expect(Dawdle\explained([$world], $suite, $byFile) === ['factory' => 12_000_000_000, 'eloquent' => 8_000_000_000, 'pdo' => 10_000_000_000],
    "a setup explains its own file's layers");
$stall = ['kind' => 'slow_sql', 'exposed_ns' => 3_000_000_000];
$reads = ['kind' => 'repeated_reads', 'exposed_ns' => 3_000_000_000];
$pdo = ['pdo' => 4_000_000_000, 'other' => 36_000_000_000];
$explained = Dawdle\explained([$stall, $reads], $pdo);
$hotspot = ['kind' => 'hotspot', 'layer' => 'pdo', 'exposed_ns' => 4_000_000_000, 'top_files' => []];
expect($explained === ['pdo' => 4_000_000_000] && Dawdle\weight($hotspot, $explained) === 0,
    'overlapping findings explain a layer at most once');
echo "OK: explained layer time\n";

// Recipes that depend on what the run observed.
$resetFinding = static fn(int $ddl, int $truncates, int $ns): string => Dawdle\advice(['kind' => 'destructive_db_reset',
    'scope' => 'setup', 'framework' => 'doctrine', 'exposed_ns' => $ns, 'ddl_ops' => $ddl, 'truncate_ops' => $truncates], []);
$truncating = $resetFinding(0, 100, 1_000_000_000);
expect(str_contains($truncating, 'DELETE') && str_contains($truncating, 'fsync'), 'slow truncation: cheaper on small tables, check durability');
expect(!str_contains($resetFinding(0, 100, 100_000_000), 'fsync'), 'control: fast truncation');
$schema = $resetFinding(10, 90, 1_000_000_000);
expect(!str_contains($schema, 'DELETE') && str_contains($schema, 'fsync'), 'schema changes are not a DELETE');
$resetHotspot = static fn(array $events, int $ns): string => Dawdle\advice(['kind' => 'hotspot', 'layer' => 'database_reset',
    'framework' => 'generic', 'exposed_ns' => $ns, 'top_files' => []], $events);
$migrating = ['MigrateFresh' => ['calls' => 2, 'inclusive_ns' => 6_000_000_000]];
expect(str_contains($resetHotspot($migrating, 6_000_000_000), 'schema:dump') && str_contains($resetHotspot($migrating, 6_000_000_000), 'fsync')
    && !str_contains($resetHotspot($migrating, 1_000_000_000), 'fsync'), 'a long reset may be the server writing');
$dumped = $resetHotspot($migrating + ['SchemaLoad' => ['calls' => 2, 'inclusive_ns' => 5_000_000_000]], 1_000_000_000);
expect(!str_contains($dumped, 'schema:dump') && str_contains($dumped, 'migrate:fresh'), 'a loaded schema dump is not advised again');
// Outside Laravel the advice names what rebuilt the database, Foundry first since it runs the others.
$rebuilt = static fn(array $events): string => $resetHotspot(array_map(static fn(int $calls): array => ['calls' => $calls,
    'inclusive_ns' => 2_000_000_000], $events), 1_000_000_000);
expect(str_contains($rebuilt(['FoundryReset' => 4, 'SchemaTool' => 8]), 'dama/doctrine-test-bundle')
    && str_contains($rebuilt(['SchemaTool' => 8]), 'SchemaTool created or dropped the schema 8 time(s)')
    && str_contains($rebuilt(['DoctrineMigrate' => 3]), 'Migrations ran 3 time(s)') && str_contains($rebuilt(['OrmPurge' => 5]), 'purger')
    && !str_contains($rebuilt(['SchemaTool' => 8]), 'artisan'), 'Doctrine and Foundry reset recipes');
$gc = static fn(array $events): string => Dawdle\advice(['kind' => 'hotspot', 'layer' => 'gc', 'framework' => 'generic',
    'exposed_ns' => 1, 'top_files' => []], $events + ['GC' => ['calls' => 10, 'inclusive_ns' => 1]]);
expect(str_contains($gc(['InitContainer' => ['calls' => 5, 'inclusive_ns' => 1]]), 'ensureKernelShutdown()')
    && !str_contains($gc(['InitContainer' => ['calls' => 4, 'inclusive_ns' => 1]]), 'ensureKernelShutdown()'), 'collections after kernel shutdowns');
expect(str_contains(Dawdle\advice(['kind' => 'slow_sql', 'framework' => 'generic', 'exposed_ns' => 1], []), 'slow file alone first'),
    'a slow statement may depend on earlier tests');
$boot = static fn(int $reload, ?string $project = null): string => Dawdle\advice(['kind' => 'hotspot', 'layer' => 'laravel_app',
    'framework' => 'laravel', 'exposed_ns' => 1_000_000_000, 'top_files' => []],
    ['ConfigReload' => ['calls' => 9, 'inclusive_ns' => $reload]], $project);
expect(str_starts_with($boot(200_000_000), 'No specific cause found. Laravel creates and boots the application for every test. It loads config')
    && str_contains($boot(200_000_000), 'WithCachedConfig'), 'a material reload leads with the caching trait');
expect(str_contains($boot(90_000_000), 'boots the application for every test. Start with what service providers do')
    && str_contains($boot(90_000_000), 'WithCachedConfig'), 'a small reload leads with the service providers');
$share = static fn(int $reload, int $layer): string => Dawdle\advice(['kind' => 'hotspot', 'layer' => 'laravel_app',
    'framework' => 'laravel', 'exposed_ns' => $layer, 'top_files' => []], ['ConfigReload' => ['calls' => 9, 'inclusive_ns' => $reload]]);
expect(str_contains($share(120_000_000, 1_000_000_000), 'test. Start with what service providers do')
    && str_contains($share(90_000_000, 200_000_000), 'test. Start with what service providers do')
    && str_contains($share(120_000_000, 200_000_000), 'test. It loads config'), 'a reload leads only past both thresholds');
$old = sys_get_temp_dir() . '/dawdle-laravel-' . getmypid();
$testing = "$old/vendor/laravel/framework/src/Illuminate/Foundation/Testing";
mkdir($testing, 0700, true);
try {
    expect(!str_contains($boot(200_000_000, $old), 'WithCachedConfig') && str_contains($boot(200_000_000, $old), 'It loads config')
        && str_contains($boot(200_000_000, $old), 'Start with what service providers do'), 'no trait this Laravel lacks');
    touch("$testing/WithCachedConfig.php");
    expect(str_contains($boot(200_000_000, $old), '(0.200 s). The WithCachedConfig testing trait loads config once per process.'),
        'an installed trait needs no hedge');
} finally {
    unlink("$testing/WithCachedConfig.php");
    for ($d = $testing; $d !== $old; $d = dirname($d)) {
        rmdir($d);
    }
    rmdir($old);
}
echo "OK: recipes from what the run observed\n";

// Lifecycle hooks: shared by several files, net of sleep, hashing and manual resets, explaining only their own layer.
$hook = static fn(string $scope, string $site, int $net, int $own, int $sleep = 0, int $hash = 0, int $ops = 0, int $unused = 0,
    int $reset = 0): string => "H\t$scope\t$site\t$net\t$own\t$sleep\t$hash\t$reset\t$ops\t$unused\n";
$hooked = static fn(string $file, string $hooks): string
    => sample(['Setup' => [1, 4_000_000], 'Execute' => [2, 1_000_000]], RUNTIME_ROW . $hooks, setup: 6_000_000, file: $file);
$base = $hook('setup', 'tests/BaseCase.php:12', 5_000_000, 4_000_000, 0, 0, 2, 1);
$trace = $hooked('tests/A.php', $base) . $hooked('tests/B.php', $base)
    . $hooked('tests/C.php', $hook('setup', 'tests/C.php:8', 5_000_000, 4_000_000));
$report = report($trace);
$shared = found($report, 'shared_lifecycle');
expect(count($shared) === 1 && $shared[0]['site'] === 'tests/BaseCase.php:12' && $shared[0]['scope'] === 'setup'
    && $shared[0]['cases'] === 2 && $shared[0]['files'] === 2 && $shared[0]['unused_db_cases'] === 2 && $shared[0]['phase_ns'] === 8_000_000
    && $shared[0]['exposed_ns'] === 10_000_000 && str_contains($shared[0]['advice'], 'in 2 of those cases it runs SQL'),
    "a hook that two files run is shared, one file's own hook is not");
expect(!found($report, 'hotspot') || !in_array('setup', array_column(found($report, 'hotspot'), 'layer'), true),
    'the shared hook explains the setup layer its own code holds');
$elsewhere = $hook('setup', 'tests/BaseCase.php:12', 5_000_000, 0);
$report = report($hooked('tests/A.php', $elsewhere) . $hooked('tests/B.php', $elsewhere));
expect(in_array('setup', array_column(found($report, 'hotspot'), 'layer'), true), 'a hook explains no setup time it did not spend');
$slept = $hook('teardown', 'tests/Pest.php:5', 5_000_000, 0, 3_000_000, 1_000_000);
$teardown = found(report($hooked('tests/A.php', $slept) . $hooked('tests/B.php', $slept)), 'shared_lifecycle')[0];
expect(Dawdle\weight($teardown, []) === 2_000_000 && !isset($teardown['unused_db_cases'])
    && str_starts_with($teardown['advice'], 'Mostly sleep inside this hook') && str_contains($teardown['advice'], 'roll back'),
    'a hook ranks without the sleep and hashing inside it');
$hashed = $hook('setup', 'tests/BaseCase.php:12', 5_000_000, 1_000_000, 0, 3_000_000);
$setup = found(report($hooked('tests/A.php', $hashed) . $hooked('tests/B.php', $hashed)), 'shared_lifecycle')[0];
expect(str_starts_with($setup['advice'], 'Mostly password hashing inside this hook: see the password_hashing finding. 2 cases in 2 files'),
    'a hook that mostly hashes points to the hashing finding');
// tearDown cleanup in a suite that already rolls back each test, against one that does not.
$cleanup = ['kind' => 'shared_lifecycle', 'scope' => 'teardown', 'site' => 'tests/TestCase.php:30', 'cases' => 4, 'files' => 2,
    'exposed_ns' => 4_000_000, 'framework' => 'laravel'];
foreach (['RefreshDatabase', 'LazyRefresh', 'DatabaseTransactions'] as $reset) {
    $advice = Dawdle\advice($cleanup, [$reset => ['calls' => 4, 'inclusive_ns' => 1]]);
    expect(str_contains($advice, 'already resets the database for each test') && str_contains($advice, 'the reset does not cover')
        && !str_contains($advice, 'roll back a transaction per test'), "teardown advice with $reset");
}
expect(str_contains(Dawdle\advice($cleanup, ['DatabaseTransactions' => ['calls' => 0, 'inclusive_ns' => 0]]), 'roll back a transaction per test'),
    'teardown advice without a per-test rollback');
// A shared tearDown that truncates: the reset finding owns that time, the hook ranks on the rest and keeps its exposure.
$truncated = static fn(string $file, string $hooks): string => sample(['Teardown' => [1, 1_000_000],
    'Direct' => [1, 6_000_000]], RUNTIME_ROW . "D\t6000000\t0\t0\t0\t1\t6000000\t0\t\t\ttests/Support/Truncates.php:9\t\n" . $hooks,
    file: $file);
$truncates = $hook('teardown', 'tests/Support/Truncates.php:7', 7_000_000, 1_000_000, ops: 1, reset: 6_000_000);
$report = report($truncated('tests/A.php', $truncates) . $truncated('tests/B.php', $truncates));
$kinds = array_column(array_filter($report['findings'], static fn(array $f): bool => !isset($f['top_files'])), 'kind');
$teardown = found($report, 'shared_lifecycle')[0];
expect($kinds === ['destructive_db_reset', 'shared_lifecycle'] && $teardown['exposed_ns'] === 14_000_000
    && $teardown['nested_reset_ns'] === 12_000_000 && Dawdle\weight($teardown, []) === 2_000_000
    && Dawdle\weight(found($report, 'destructive_db_reset')[0], []) === 12_000_000, 'a hook ranks without the manual reset inside it');
expect(str_starts_with($teardown['advice'], 'Mostly schema resets or truncations inside this hook: see the destructive_db_reset finding. '),
    'a hook that mostly resets points to the reset finding');
// The same hook running other statements while the reset runs elsewhere keeps its whole weight.
$other = $hook('teardown', 'tests/Support/Truncates.php:7', 7_000_000, 1_000_000, ops: 1);
$report = report($truncated('tests/A.php', $other) . $truncated('tests/B.php', $other));
$teardown = found($report, 'shared_lifecycle')[0];
expect(array_column($report['findings'], 'kind')[0] === 'shared_lifecycle' && $teardown['nested_reset_ns'] === 0
    && Dawdle\weight($teardown, []) === 14_000_000, 'a hook keeps the weight of work that is not a reset');
$pest = $hook('setup', 'tests/Pest.php:5', 5_000_000, 4_000_000);
expect(str_contains(found(report($hooked('tests/A.php', $pest) . $hooked('tests/B.php', $pest)), 'shared_lifecycle')[0]['advice'], '->in()'),
    'Pest hooks are narrowed by directory');
$clipped = report(str_replace("T\t10000000\t0\t", "T\t10000000\t8\t", $hooked('tests/A.php', $base) . $hooked('tests/B.php', $base)));
expect(!found($clipped, 'shared_lifecycle') && $clipped['totals']['clipped_limits'] === ['lifecycle_hooks' => 2], 'a full hook table drops hooks');
$small = $hook('setup', 'tests/BaseCase.php:12', 2_000_000, 1_000_000, 0, 0, 1, 1);
$twice = found(report($hooked('tests/A.php', $small . $small) . $hooked('tests/B.php', $base)), 'shared_lifecycle');
expect(count($twice) === 1 && $twice[0]['exposed_ns'] === 9_000_000 && $twice[0]['unused_db_cases'] === 2, 'hooks that share a site add up');
foreach ([$hook('setup', 'x.php:1', 0, 0), $hook('setup', 'x.php:1', 5, 3, 2, 1), $hook('teardown', 'x.php:1', 5, 0, 0, 0, 2, 1),
    $hook('setup', 'x.php:1', 5, 0, 0, 0, 0, 1), $hook('setup', 'x.php:1', 7_000_000, 0), $hook('setup', 'x.php:1', 5, 0, 0, 0, 3),
    $hook('body', 'x.php:1', 5, 0), $hook('setup', '', 5, 0), $hook('setup', 'x.php:1', 5, 3, reset: 3)] as $bad) {
    try {
        report($hooked('tests/A.php', $bad));
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException("invalid lifecycle hook accepted: $bad");
}
$merged = new Dawdle\Findings();
$merged->import([Dawdle\shardFinding(json_decode(json_encode($shared[0]), flags: JSON_THROW_ON_ERROR))], 0);
$again = $merged->report(0.0, ['layers_ns' => ['setup' => 1], 'wall_ns' => 1], []);
expect($again[0]['unused_db_cases'] === 2 && $again[0]['phase_ns'] === 8_000_000 && $again[0]['files'] === 2, 'a merge keeps hook evidence');
echo "OK: shared lifecycle hooks\n";

// A child factory that roots of several files build is one shared dependency, beside each root's cascade.
$built = static fn(string $file, string $root): string => sample(['Factory' => [4, 5_000_000]], RUNTIME_ROW
    . "F\t2\t2\t2\t5000000\t5000000\t0\nC\t$root\t2\t0\t5000000\t0\t5000000\nC\tUserFactory\t0\t2\t3000000\t3000000\t0\n", file: $file);
$cascades = found(report($built('tests/PostTest.php', 'PostFactory') . $built('tests/CommentTest.php', 'CommentFactory')), 'factory_cascade');
$child = array_values(array_filter($cascades, static fn(array $f): bool => ($f['scope'] ?? null) === 'child'));
expect(count($cascades) === 3 && count($child) === 1 && $child[0]['factory'] === 'UserFactory' && $child[0]['cases'] === 2
    && $child[0]['files'] === 2 && $child[0]['exposed_ns'] === 6_000_000 && str_starts_with($child[0]['advice'], 'UserFactory is built for other factories'),
    'two roots share one child factory');
expect(count(found(report($built('tests/PostTest.php', 'PostFactory') . $built('tests/PostTest.php', 'PostFactory')), 'factory_cascade')) === 1,
    "one file's child factory is its root's cascade");
// The common antipattern: a test creates a User, then a Post whose definition creates another User.
$again = static fn(string $file): string => sample(['Factory' => [3, 5_000_000]], RUNTIME_ROW
    . "F\t2\t1\t2\t7000000\t4000000\t0\nC\tPostFactory\t1\t0\t4000000\t0\t4000000\nC\tUserFactory\t1\t1\t5000000\t2000000\t0\n", file: $file);
$cascades = found(report($again('tests/PostTest.php') . $again('tests/CommentTest.php')), 'factory_cascade');
expect(count($cascades) === 1 && ($cascades[0]['scope'] ?? null) === 'child' && $cascades[0]['factory'] === 'UserFactory'
    && $cascades[0]['exposed_ns'] === 4_000_000 && $cascades[0]['files'] === 2, 'a child the test also creates is shared');
// A lone Post builds its only User for the Post: nothing to share.
$alone = static fn(string $file): string => sample(['Factory' => [2, 5_000_000]], RUNTIME_ROW
    . "F\t1\t1\t2\t4000000\t4000000\t0\nC\tPostFactory\t1\t0\t4000000\t0\t4000000\nC\tUserFactory\t0\t1\t2000000\t2000000\t0\n", file: $file);
expect(!found(report($alone('tests/PostTest.php') . $alone('tests/CommentTest.php')), 'factory_cascade'), 'one child build is not shared');
// A child is part of its roots' cascades: the factory layer counts it once.
$both = report($built('tests/PostTest.php', 'PostFactory') . $built('tests/CommentTest.php', 'CommentFactory'));
$located = array_values(array_filter($both['findings'], static fn(array $f): bool => !isset($f['top_files'])));
$roots = array_values(array_filter($located, static fn(array $f): bool => !isset($f['scope'])));
$layers = ['factory' => 20_000_000];
expect(count($roots) === 2 && Dawdle\explained($located, $layers) === Dawdle\explained($roots, $layers)
    && Dawdle\explained($roots, $layers)['factory'] === 10_000_000, 'a child factory explains no time twice');
echo "OK: shared child factories\n";

// Worker traces: one file seen by two processes is one file, its cases add up.
$workerSpool = sys_get_temp_dir() . '/dawdle-workers-' . getmypid();
mkdir($workerSpool, 0700);
try {
    $one = sample(['Sleep' => [1, 5_000_000]], site: 'tests/Wait.php:3');
    file_put_contents("$workerSpool/1-0.trace", "W\t5\n" . $one . "END\n");
    file_put_contents("$workerSpool/2-0.trace", "W\t5\n" . $one . "END\n");
    $merged = Dawdle\readSpool($workerSpool, 0.0, serial: false);
    $s = found($merged, 'sleep')[0];
    expect($merged['totals']['tests'] === 2 && $s['cases'] === 2 && $s['files'] === 1 && $s['exposed_ns'] === 10_000_000,
        'worker traces sum cases, share files');
} finally {
    array_map('unlink', glob("$workerSpool/*") ?: []);
    rmdir($workerSpool);
}
echo "OK: worker findings\n";

// Dataset churn: the rows of one method that mostly rebuild the app, reset the database or run hooks.
$row = static fn(int $overhead = 7_000_000, array $more = [], string $file = 'tests/RulesTest.php', string $method = 'testRules', int $wall = 10_000_000): string
    => sample(['AppRefresh' => [1, $overhead]] + $more, file: $file, method: $method, wall: $wall);
$rows = static fn(int $n, mixed ...$args): string => str_repeat($row(...$args), $n);
$churn = found(report($rows(10)), 'dataset_churn');
expect(count($churn) === 1 && $churn[0]['site'] === 'tests/RulesTest.php::testRules' && $churn[0]['cases'] === 10
    && $churn[0]['exposed_ns'] === 70_000_000 && $churn[0]['wall_ns'] === 100_000_000 && $churn[0]['body_sql_ops'] === 0
    && $churn[0]['body_requests'] === 0 && $churn[0]['framework'] === 'laravel' && $churn[0]['files'] === 1
    && $churn[0]['examples'][0]['case_index'] === 1 && Dawdle\weight($churn[0], []) === 70_000_000,
    'ten rows that spend most of their time in the wrapper');
expect(str_contains($churn[0]['advice'], 'runs 10 rows and spends 70% of their time')
    && str_contains($churn[0]['advice'], 'The rows run no SQL or request: if they use no container or facades, extend PHPUnit\Framework\TestCase instead of Tests\TestCase.'),
    'dataset advice without SQL or requests');
expect(!found(report($rows(9)), 'dataset_churn'), 'nine rows are not a data set');
expect(!found(report($rows(10, 5_900_000)), 'dataset_churn') && found(report($rows(10, 6_000_000)), 'dataset_churn'), 'sixty percent of the time');
expect(!found(report(str_repeat(sample(file: 'tests/RulesTest.php', method: '?'), 10)), 'dataset_churn'), 'an unnamed method groups nothing');
expect(!found(report($rows(10), 70.1), 'dataset_churn') && found(report($rows(10), 70), 'dataset_churn'), 'dataset churn respects min_ms');
// Rows are grouped by file and method: two files or two methods that share ten rows do not make one data set.
expect(!found(report($rows(5) . $rows(5, 7_000_000, [], 'tests/OtherTest.php') . $rows(5, 7_000_000, [], 'tests/RulesTest.php', 'testOther')),
    'dataset_churn'), 'rows of other files or methods are not counted');
// Only the wrapper counts: setUp work like SQL, a sleep or hashing is its own layer and is never in the overhead.
$sleepy = found(report($rows(10, 7_000_000, ['Sleep' => [1, 2_000_000]], wall: 20_000_000)), 'dataset_churn');
expect(!$sleepy, 'a sleep in the rows is not wrapper time');
$wrapped = found(report(str_repeat(sample(['Setup' => [1, 3_000_000], 'Teardown' => [1, 1_000_000], 'Kernel' => [1, 1_000_000],
    'LazyRefresh' => [1, 1_000_000], 'AppRefresh' => [1, 1_000_000], 'Execute' => [2, 1_000_000], 'Request' => [1, 1_000_000]],
    file: 'tests/RulesTest.php', method: 'testRules'), 10)), 'dataset_churn')[0];
expect($wrapped['exposed_ns'] === 70_000_000 && $wrapped['body_sql_ops'] === 20 && $wrapped['body_requests'] === 10
    && str_contains($wrapped['advice'], 'Validator::make() without an HTTP request or database per row')
    && str_contains($wrapped['advice'], 'keep one functional test of the endpoint'), 'wrapper layers and a Laravel body');
$recipes = [
    ['Kernel', 'ValidatorInterface without a kernel boot or database per row'],
    ['Setup', 'validate them without a request or database per row'],
];
foreach ($recipes as [$event, $text]) {
    $trace = str_repeat(sample([$event => [1, 7_000_000], 'Request' => [1, 1_000_000]], method: 'testRules'), 10);
    $advice = found(report($trace), 'dataset_churn')[0]['advice'];
    expect(str_contains($advice, $text) && str_ends_with($advice, 'can be asserted together in one test.'), "dataset advice for $event");
}
$advice = static fn(array $events): string => found(report(str_repeat(sample($events, method: 'testRules'), 10)), 'dataset_churn')[0]['advice'];
expect(str_contains($advice(['Kernel' => [1, 7_000_000]]),
        'if they use no container services, extend PHPUnit\\Framework\\TestCase instead of KernelTestCase or WebTestCase.')
    && str_contains($advice(['Teardown' => [1, 7_000_000]]), 'spends 70% of their time on work each row repeats: setUp() and tearDown(). '
        . 'The rows run no SQL or request: build in setUpBeforeClass() what they only read, or extend PHPUnit\\Framework\\TestCase'),
    'dataset advice without a body');
// SQL without a request is no endpoint: no validator, no functional test.
$sql = $advice(['AppRefresh' => [1, 7_000_000], 'Execute' => [1, 1_000_000]]);
expect(str_contains($sql, 'Rows that only read') && !str_contains($sql, 'Validator') && !str_contains($sql, 'endpoint'), 'dataset advice with SQL only');
// Outbound HTTP, a child process or a driver Dawdle does not see are body work too.
expect(str_contains($advice(['AppRefresh' => [1, 7_000_000]]), 'The rows run no SQL or request'), 'a quiet body');
$outboundRow = "T\t10000000\t0\t0\t0\t0\t0\t0\tTest.php\tSample\ttestRules\t\t\nX\t0\t0\t0\t0\t0\t\t\t0\t0\t\t\t0\t0\n" . RUNTIME_ROW
    . "G\tAppRefresh\t1\t7000000\t7000000\nG\tOutboundHttp\t1\t1000000\t1000000\tTest.php:4\t\t0\t0\t0\t0\nG\tCase\t1\t2000000\t10000000\n.\n";
$outbound = found(report(str_repeat($outboundRow, 10)), 'dataset_churn')[0];
expect($outbound['body_other_cases'] === 10 && !str_contains($outbound['advice'], 'The rows run no SQL or request'), 'a body with outbound HTTP is not quiet');
// Time inside a request to the application is no outbound HTTP: requests count on their own.
$inbound = found(report(str_repeat(sample(['AppRefresh' => [1, 7_000_000], 'Request' => [1, 1_000_000]], method: 'testRules', http: 1_000_000), 10)),
    'dataset_churn')[0];
expect($inbound['body_other_cases'] === 0 && $inbound['body_requests'] === 10, 'control: an inbound request is not other body I/O');
// Unit-test rows of a millisecond repeat nothing worth sharing, whatever their share of overhead.
expect(!found(report($rows(10, 1_999_999, [], wall: 2_500_000)), 'dataset_churn') && found(report($rows(10, 2_000_000, [], wall: 2_500_000)), 'dataset_churn'),
    'dataset churn needs 2 ms of overhead per row');
// It locates rows by method and never claims the layers' time: hotspots and the boot findings keep theirs.
$report = report($rows(10, 7_000_000, ['Kernel' => [1, 1_000_000]]));
expect(Dawdle\explained(found($report, 'dataset_churn'), ['laravel_app' => 70_000_000]) === [], 'dataset churn explains no layer time');
// The boot findings and the layer hotspots keep reporting what they locate: the data set is another view of the same time.
expect(found($report, 'over_booted_test') && found($report, 'dataset_churn'), 'dataset churn beside over_booted_test');
$setUp = report(str_repeat(sample(['Setup' => [1, 7_000_000], 'Execute' => [1, 1_000_000]], file: 'tests/RulesTest.php', method: 'testRules'), 10));
expect($setUp['findings'][0]['kind'] === 'dataset_churn' && in_array('setup', array_column(found($setUp, 'hotspot'), 'layer'), true),
    'dataset churn leaves the setup hotspot');
// Worker traces split a data set: its rows add up across processes, and the shard keeps it.
$dataSpool = sys_get_temp_dir() . '/dawdle-dataset-' . getmypid();
mkdir($dataSpool, 0700);
try {
    foreach ([1, 2] as $worker) {
        file_put_contents("$dataSpool/$worker-0.trace", "W\t5\n" . $rows(6) . "END\n");
    }
    $split = Dawdle\readSpool($dataSpool, 0.0, serial: false);
    $joined = found($split, 'dataset_churn')[0];
    expect($joined['cases'] === 12 && $joined['exposed_ns'] === 84_000_000 && $joined['wall_ns'] === 120_000_000
        && $joined['examples'][0]['case_index'] === 1, 'dataset rows add up across workers');
    expect($joined['examples'][0]['body_other_cases'] === 0, 'a data set counts rows with other body I/O');
    $merged = new Dawdle\Findings();
    $shard = Dawdle\shardFinding(json_decode(json_encode($joined), flags: JSON_THROW_ON_ERROR));
    $merged->import([$shard], 0);
    $merged->import([$shard], 12);
    $again = $merged->report(0.0, ['layers_ns' => ['laravel_app' => 1], 'wall_ns' => 1], [])[0];
    expect($again['kind'] === 'dataset_churn' && $again['cases'] === 24 && $again['exposed_ns'] === 168_000_000
        && $again['wall_ns'] === 240_000_000 && $again['body_sql_ops'] === 0 && str_contains($again['advice'], 'runs 24 rows and spends 70%'),
        'a merge adds the rows of a data set');
} finally {
    array_map('unlink', glob("$dataSpool/*") ?: []);
    rmdir($dataSpool);
}
echo "OK: dataset churn\n";

// A per-test truncation names itself, and the conditions under which a transaction could replace it.
$truncated = $resetHotspot(['DatabaseTruncation' => ['calls' => 40, 'inclusive_ns' => 6_000_000_000],
    'MigrateFresh' => ['calls' => 1, 'inclusive_ns' => 1_000_000_000]], 6_000_000_000);
expect(str_contains($truncated, 'DatabaseTruncation ran 40 time(s)') && str_contains($truncated, '$seed')
    && str_contains($truncated, 'AUTO_INCREMENT') && str_contains($truncated, 'committed') && !str_contains($truncated, 'migrate:fresh')
    && str_contains($truncated, 'fsync'), 'DatabaseTruncation before each test');
// Rows that mostly reset the database, slowly, may only be waiting for the server to write.
$resetRows = static fn(int $reset): array => found(report(str_repeat(sample(['DatabaseTruncation' => [1, $reset], 'AppRefresh' => [1, 1_000_000]],
    method: 'testRules', wall: $reset + 2_000_000), 10)), 'dataset_churn');
$slowReset = $resetRows(20_000_000)[0];
expect($slowReset['database_reset_ns'] === 200_000_000 && str_contains($slowReset['advice'], 'At least half of it is the database reset. ' . Dawdle\DURABILITY),
    'dataset churn of slow resets warns about durability');
expect(!str_contains($resetRows(9_000_000)[0]['advice'], 'fsync') && !str_contains($advice(['AppRefresh' => [1, 7_000_000]]), 'fsync'),
    'control: fast resets and boots');
// A kernel that rebuilds its container on reboot is not fixed by sharing one kernel per test.
$rebooting = static fn(int $builds): string => found(report(sample(['InitContainer' => [5, 5_000_000], 'BuildContainer' => [$builds, 2_000_000]])),
    'kernel_reboot_churn')[0]['advice'];
expect(str_contains($rebooting(2), 'built the kernel container 2 times') && str_contains($rebooting(2), 'invalidates it')
    && !str_contains($rebooting(2), 'disableReboot'), 'repeated container builds lead the reboot recipe');
expect(str_contains($rebooting(1), 'disableReboot()'), 'control: a cold cache builds once');
// Compiling the container is part of building it.
$compiled = found(report(sample(['InitContainer' => [5, 5_000_000], 'BuildContainer' => [2, 2_000_000], 'Compile' => [2, 3_000_000]])),
    'kernel_reboot_churn')[0];
expect($compiled['container_builds'] === 2 && $compiled['container_build_ns'] === 5_000_000, 'container build time includes its compilation');
$churned = found(report(str_repeat(sample(['InitContainer' => [5, 5_000_000], 'BuildContainer' => [1, 2_000_000]]), 2)), 'kernel_reboot_churn')[0];
expect($churned['container_builds'] === 2 && $churned['container_build_ns'] === 4_000_000 && !str_contains($churned['advice'], 'disableReboot'),
    'builds add up across the cases of a finding');
// With few cases per process, compiled code is only reused across processes through OPcache's file cache.
$autoloadHint = static fn(int $processes): string => Dawdle\advice(['kind' => 'hotspot', 'layer' => 'autoload', 'framework' => 'generic',
    'exposed_ns' => 1, 'top_files' => []], [], null, 10, $processes);
expect(str_contains($autoloadHint(5), 'opcache.file_cache') && !str_contains($autoloadHint(5), 'dump-autoload')
    && str_starts_with($autoloadHint(4), 'No specific cause found. Classes load and compile during the cases. Optimize the autoloader'),
    'autoload recipe follows the cases per process');
expect(Dawdle\fewCasesPerProcess(10, 5) && !Dawdle\fewCasesPerProcess(10, 4) && !Dawdle\fewCasesPerProcess(1, 1)
    && !Dawdle\fewCasesPerProcess(2, 1) && Dawdle\fewCasesPerProcess(2, 2), 'cases per process');
$twoSerial = Dawdle\advice(['kind' => 'hotspot', 'layer' => 'autoload', 'framework' => 'generic',
    'exposed_ns' => 1, 'top_files' => []], [], null, 2, 1);
expect(!str_contains($twoSerial, 'process isolation') && !str_contains($twoSerial, 'worker')
    && str_contains($twoSerial, 'dump-autoload'), 'two serial tests do not mention process isolation or workers');
$processSpool = sys_get_temp_dir() . '/dawdle-processes-' . getmypid();
mkdir($processSpool, 0700);
try {
    foreach ([1, 2, 3] as $worker) {
        file_put_contents("$processSpool/$worker-0.trace", "W\t5\n" . sample(['Autoload' => [500, 8_000_000]]) . "END\n");
    }
    $isolated = found(Dawdle\readSpool($processSpool, 0.0, serial: false), 'hotspot');
    expect($isolated[0]['layer'] === 'autoload' && str_contains($isolated[0]['advice'], 'only one or two cases on average'), 'one process per case');
    // Each worker builds its cold container once: that is no invalidation.
    array_map('unlink', glob("$processSpool/*") ?: []);
    foreach ([1, 2] as $worker) {
        file_put_contents("$processSpool/$worker-0.trace", "W\t5\n" . sample(['InitContainer' => [5, 5_000_000],
            'BuildContainer' => [1, 2_000_000]]) . sample(['InitContainer' => [5, 5_000_000]]) . "END\n");
    }
    $cold = found(Dawdle\readSpool($processSpool, 0.0, serial: false), 'kernel_reboot_churn')[0];
    expect($cold['container_builds'] === 2 && str_contains($cold['advice'], 'disableReboot()'), 'cold builds across workers');
    // Eight workers, one of them running the only case: its six builds are no cold cache in eight processes.
    array_map('unlink', glob("$processSpool/*") ?: []);
    file_put_contents("$processSpool/1-0.trace", "W\t5\n" . sample(['InitContainer' => [5, 5_000_000], 'BuildContainer' => [6, 2_000_000]]) . "END\n");
    foreach (range(2, 8) as $worker) {
        file_put_contents("$processSpool/$worker-0.trace", "W\t5\n" . sample() . "END\n");
    }
    $lone = found(Dawdle\readSpool($processSpool, 0.0, serial: false), 'kernel_reboot_churn')[0];
    expect($lone['cases'] === 1 && str_contains($lone['advice'], 'built the kernel container 6 times') && !str_contains($lone['advice'], 'disableReboot'),
        'builds are compared with the processes that ran the cases');
    array_map('unlink', glob("$processSpool/*") ?: []);
    file_put_contents("$processSpool/1-0.trace", "W\t5\n" . str_repeat(sample(['InitContainer' => [5, 5_000_000],
        'BuildContainer' => [1, 2_000_000]]), 4) . "END\n");
    file_put_contents("$processSpool/2-0.trace", "W\t5\n" . sample() . "END\n");
    expect(!str_contains(found(Dawdle\readSpool($processSpool, 0.0, serial: false), 'kernel_reboot_churn')[0]['advice'], 'disableReboot'),
        'one worker rebuilding its container');
} finally {
    array_map('unlink', glob("$processSpool/*") ?: []);
    rmdir($processSpool);
}
echo "OK: truncation, durable rows, container rebuilds and isolated autoload\n";

// Every excluded case counts by reason, beyond the ten listed.
$exclusions = str_repeat("I\tprocess_isolation\t/app/tests/A.php\ttestA\n", 11) . "I\tfiber\t/app/tests/B.php\ttestB\n";
$excludedReport = report($exclusions . sample());
expect($excludedReport['totals']['invalid_tests'] === 12 && count($excludedReport['excluded']) === 10
    && $excludedReport['totals']['excluded_by_reason'] === ['fiber' => 1, 'process_isolation' => 11], 'excluded cases by reason');
expect(!isset(report(sample())['totals']['excluded_by_reason']), 'no reasons without exclusions');
echo "OK: excluded cases by reason\n";
