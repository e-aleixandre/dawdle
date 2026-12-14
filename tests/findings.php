<?php

declare(strict_types=1);

require __DIR__ . '/reader.php';
require dirname(__DIR__) . '/src/spool.php';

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
    string $site = '', string $packages = '', string $file = 'Test.php', int $peak = 0, string $hash = "\t"): string
{
    $self = $wall;
    $rows = '';
    foreach ($events as $name => [$calls, $time]) {
        $self -= $time;
        $rows .= "G\t$name\t$calls\t$time\t$time\n";
    }
    return "T\t$wall\t0\t0\t0\t$peak\t$setup\t0\t$file\t$class\ttestRun\t$site\t$packages\nX\t0\t0\t0\t0\t0\t$hash\t\t\n"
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
    return "M\t$start\t$end\t$start\t$peak\t$collected\t0\t0\t0\t\t\n";
}

$gc = ['GC' => [3, 5_000_000]];
$low = sample($gc, runtimeRow(0, 299));
expect(isset(findings($low, 5)['gc_thrashing']) && !report($low, 5.01)['findings'], 'inclusive GC threshold');
expect(!isset(findings(sample($gc, runtimeRow(0, 300)))['gc_thrashing']), 'efficient collections');
expect(isset(findings(sample(['GC' => [10, 100]], runtimeRow(0, 5000)))['gc_thrashing']), 'frequent GC');

$large = sample([], runtimeRow(4 << 20));
$small = sample([], runtimeRow(2 << 20));
expect(!findings($large) && !findings(sample() . $large, 11), 'warm-up and min_ms');
expect(findings(sample() . $large)['memory_retention'][0]['examples'][0]['retained_over'] === 'case', 'case retention');
$series = sample() . str_repeat($small, 8);
$file = findings($series, 80)['memory_retention'][0];
$witness = $file['examples'][0];
expect($file['file'] === 'Test.php' && $file['cases'] === 8 && $witness['retained_over'] === 'file'
    && $witness['retained_bytes'] === 16 << 20 && $witness['case_index'] === 2, 'file retention');
expect(!findings($series . sample([], runtimeRow(-1))), 'signed release cancels growth');
$retained = findings(sample() . str_repeat($large, 4))['memory_retention'];
expect(count($retained) === 1 && $retained[0]['cases'] === 4 && $retained[0]['exposed_ns'] === 40_000_000
    && count($retained[0]['examples']) === Dawdle\FINDING_EXAMPLES
    && array_unique(array_column($retained[0]['examples'], 'retained_over')) === ['case'], 'one finding per file, no file duplicate');
expect(isset(findings(sample() . str_repeat($large, 4), 11)['memory_retention']), 'case retention summed over the suite');

$fixed = findings(sample(['Sleep' => [1, 1000]]))['sleep'][0];
$poll = findings(sample(['Sleep' => [5, 1000]]))['sleep'][0];
expect($fixed['pattern'] === 'fixed' && $poll['pattern'] === 'polling', 'repeated sleeps');
expect(str_contains($poll['advice'], 'Wait on the condition itself'), 'safe polling advice');
$wait = findings(sample(['Wait' => [1, 1]]))['hotspot'][0];
expect($wait['layer'] === 'process' && !isset($wait['site']) && !isset($wait['packages']), 'no synthetic site');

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
expect(!findings($cases), 'do not pool unrelated classes, patterns or light setups');
$cases .= $fixture(7_000_000);
$world = findings($cases, 21)['repeated_fixture_world'][0] ?? [];
expect(($world['cases'] ?? 0) === 3 && $world['file'] === 'Test.php' && $world['examples'][0]['shared_cases'] === 3
    && !findings($cases, 21.1), 'combined setup exposure');
$bootSetup = sample(['Setup' => [1, 200_000], 'AppRefresh' => [1, 9_000_000]], RUNTIME_ROW . "A\t0\t0\t1\t0\t200000\n", 9_200_000);
expect(!isset(findings(str_repeat($bootSetup, 3))['repeated_fixture_world']), 'factory does not inherit boot time');
echo "OK: suite patterns\n";

function databaseCase(int $max, int $count, int $stalled): string
{
    $measurements = "D\t$max\t$count\t$stalled\t0\t0\t0\tTest.php:5\t\t\t\n";
    return "T\t1000000000\t0\t0\t0\t0\t0\t0\tTest.php\tTest\tqueries\t\t\nX\t0\t0\t0\t0\t0\t\t\t\t\n"
        . RUNTIME_ROW . $measurements . "G\tExecute\t1000\t700000000\t700000000\nG\tCase\t1\t300000000\t1000000000\n.\n";
}

$blocked = databaseCase(250_000_000, 2, 500_000_000);
$slow = findings($blocked, 500)['slow_sql'][0];
expect($slow['stalled_ops'] === 2 && $slow['max_sql_op_ns'] === 250_000_000 && $slow['site'] === 'Test.php:5'
    && !findings($blocked, 500.001), 'stalled time against the suite threshold');
expect(!findings(databaseCase(249_999_999, 0, 0)) && !findings(databaseCase(250_000_000, 1, 250_000_000)), 'fast or not dominant');
$reset = sample(['Direct' => [1, 500]], RUNTIME_ROW . "D\t500\t0\t0\t0\t1\t500\t\t\t\t\n");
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
    return "T\t10000000\t0\t0\t0\t0\t0\t0\tTest.php\tSample\ttestRun\t\t\nX\t0\t0\t0\t0\t0\t\t\t\t\n" . RUNTIME_ROW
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
$hash = fn(string $event) => findings(sample([$event => [1, 2_000_000]], hash: "app/User.php:7\t"))['password_hashing'][0];
$laravelHash = $hash('LaravelHash');
$symfonyHash = $hash('Hasher');
expect($laravelHash['scope'] === 'app' && $laravelHash['site'] === 'app/User.php:7' && $laravelHash['framework'] === 'laravel'
    && str_contains($laravelHash['advice'], 'BCRYPT_ROUNDS'), 'Laravel hashing recipe');
expect($symfonyHash['framework'] === 'symfony' && str_contains($symfonyHash['advice'], 'security.yaml')
    && str_contains($symfonyHash['advice'], 'cost: 4') && !str_contains($symfonyHash['advice'], 'BCRYPT'), 'Symfony hashing recipe');
$factories = "F\t2\t2\t3\t600\t500\nC\tRootFactory\t2\t0\t600\nC\tChildFactory\t0\t2\t400\n";
$cascade = fn(string $event) => findings(sample([$event => [4, 600]], RUNTIME_ROW . $factories))['factory_cascade'][0];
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
expect($doctrine['framework'] === 'doctrine' && str_contains($doctrine['advice'], 'JOIN FETCH'), 'Doctrine reads recipe');
echo "OK: framework recipes\n";

// N+1 queries are cheap on a local database: the count reports them, not the time.
$counted = $reads('EloquentModel', 16, 300_000, 10);
expect($counted !== null && $counted['peak_select_count'] === 16 && $counted['site'] === 'tests/ReadTest.php:8'
    && $counted['exposed_ns'] === 300_000, 'many identical SELECTs whatever their time');
expect($reads('EloquentModel', 6, 300_000, 10) === null, 'few fast identical SELECTs stay below min_ms');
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
$bigFactories = "F\t2\t2\t3\t5000000\t5000000\nC\tRootFactory\t2\t0\t5000000\nC\tChildFactory\t0\t2\t4000000\n";
$foundry = sample(['Foundry' => [4, 5_000_000]], RUNTIME_ROW . $bigFactories);
$doc = report($foundry);
expect(in_array('factory_cascade', array_column($doc['findings'], 'kind'), true) && !in_array('foundry', $layerOf($doc), true),
    'Foundry cascade explains the foundry layer');
$doc = report(sample(['Foundry' => [4, 5_000_000]]));
expect(in_array('foundry', $layerOf($doc), true), 'control: Foundry time without a cascade is a hotspot');
$churn = report(sample(['AppRefresh' => [5, 5_000_000]]));
expect(isset(findings(sample(['AppRefresh' => [5, 5_000_000]]))['kernel_reboot_churn']) && !in_array('laravel_app', $layerOf($churn), true),
    'Laravel reboot churn explains laravel_app');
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
$resetAdvice = fn(string $event) => findings(sample([$event => [1, 100], 'Direct' => [1, 500]], RUNTIME_ROW . "D\t500\t0\t0\t0\t1\t500\t\t\t\t\n"))['destructive_db_reset'][0]['advice'];
$doctrineOnly = $resetAdvice('Flush');
expect(str_contains($doctrineOnly, 'beginTransaction()') && str_contains($doctrineOnly, 'rollBack()')
    && !str_contains($doctrineOnly, 'dama'), 'Doctrine-only reset recipe');
expect(str_contains($resetAdvice('Kernel'), 'dama/doctrine-test-bundle'), 'Symfony reset recipe');
echo "OK: reset recipes\n";

// Located findings rank by exposure; unexplained layers follow however large; the terminal shows two.
$located = str_repeat(sample(['Sleep' => [1, 1_000_000]], wall: 100_000_000, site: 'tests/A.php:1'), 1);
$ordered = report($located . sample(['Sleep' => [1, 2_000_000]], wall: 100_000_000, site: 'tests/B.php:1', file: 'B.php'))['findings'];
$kinds = array_map(static fn(array $f): string => isset($f['top_files']) ? 'layer' : 'located', $ordered);
expect($kinds === ['located', 'located', 'layer'] && $ordered[0]['site'] === 'tests/B.php:1'
    && $ordered[2]['exposed_ns'] > $ordered[0]['exposed_ns'], 'located findings first, layer hotspot last despite its size');
$many = report(sample(['Setup' => [1, 30_000_000], 'Teardown' => [1, 20_000_000]], wall: 100_000_000), 0);
$manyLayers = array_filter($many['findings'], static fn($f) => isset($f['top_files']));
expect(count($manyLayers) >= 3, 'control: three layer hotspots exist');
ob_start();
Dawdle\humanFindings($many['findings'], 100_000_000, 0.0);
$shown = ob_get_clean();
expect(substr_count($shown, 'hotspot ') === 2 && str_contains($shown, '+1 more finding(s)'), 'terminal shows two layer hotspots');
echo "OK: finding order\n";

// Worker traces: one file seen by two processes is one file, its cases add up.
$workerSpool = sys_get_temp_dir() . '/dawdle-workers-' . getmypid();
mkdir($workerSpool, 0700);
try {
    $one = sample(['Sleep' => [1, 5_000_000]], site: 'tests/Wait.php:3');
    file_put_contents("$workerSpool/1-0.trace", "W\t1\n" . $one . "END\n");
    file_put_contents("$workerSpool/2-0.trace", "W\t1\n" . $one . "END\n");
    $merged = Dawdle\readSpool($workerSpool, 0.0, serial: false);
    $s = found($merged, 'sleep')[0];
    expect($merged['totals']['tests'] === 2 && $s['cases'] === 2 && $s['files'] === 1 && $s['exposed_ns'] === 10_000_000,
        'worker traces sum cases, share files');
} finally {
    array_map('unlink', glob("$workerSpool/*") ?: []);
    rmdir($workerSpool);
}
echo "OK: worker findings\n";
