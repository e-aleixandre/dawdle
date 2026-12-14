<?php
declare(strict_types=1);

namespace Dawdle;

/**
 * Streaming analyzer. Reads one process trace written by the extension and
 * builds the dawdle/1 report. Loaded by the CLI via require; it has no side effects.
 */

require __DIR__ . '/signals.php';
require __DIR__ . '/suite.php';

const SCHEMA = 'dawdle/1';

/** Per-operation stall threshold, mirrored by STALL_NS in the native probe. */
const STALL_NS = 250_000_000;

/** Shortest library sleep that can count as retry back-off, mirrored by RETRY_SLEEP_NS. */
const RETRY_SLEEP_NS = 1_000_000;

/** Each of these layers also has a case-local signal with a caller site. */
const BOUNDARIES = [
    'outbound_http' => ['OutboundHttp'], 'redis' => ['Redis'], 'crypto_kdf' => ['CryptoKdf'],
    'mailer' => ['Mailer'], 'blade' => ['Blade'], 'bus' => ['Bus'], 'filesystem_scan' => ['FilesystemScan'],
];

/** Layer name => event names whose exclusive time belongs to it. */
const LAYERS = [
    'managed' => ['Managed'], 'scan_other' => ['Scan', 'Insert'], 'recompute' => ['Recompute'],
    'orm' => ['Write', 'Flush', 'Clear', 'Hydrate', 'Metadata', 'Read', 'DoctrineLazyLoad'],
    'pdo' => ['Prepare', 'Execute', 'Direct', 'Fetch', 'Connect', 'Transaction'], 'dbal' => ['DBAL'],
    'profiler' => ['SymfonyProfiler', 'DoctrineDebug', 'DoctrineLogger', 'LaravelQueryLog'],
    'kernel' => ['Kernel', 'InitContainer', 'Container', 'Compile'], 'foundry' => ['Foundry'], 'alice' => ['Alice'],
    'data_fixtures' => ['DataFixtures'], 'fixture_convention' => ['FixtureConvention'], 'sleep' => ['Sleep'],
    'process' => ['Wait', 'Poll', 'Spawn'], 'gc' => ['GC'],
    'hasher' => ['Hasher', 'LaravelHash', 'Bcrypt', 'Argon', 'PasswordHash', 'PasswordVerify', 'FactoryBcrypt', 'FactoryArgon', 'FactoryHash'],
    'twig' => ['Twig'], 'framework' => ['Serializer', 'Validator', 'Messenger'],
    'laravel_app' => ['AppRefresh', 'AppBootstrap', 'AppBoot'],
    'database_reset' => ['LazyRefresh', 'RefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation', 'DatabaseTransactions', 'MigrateFresh', 'Migrate', 'Rollback'],
    'eloquent' => ['EloquentModel', 'EloquentBuilder', 'LazyLoad'], 'connection' => ['Connection', 'QueryEvent'],
    'factory' => ['Factory', 'FactoryItem'], 'faker' => ['Faker'],
    'mockery' => ['MockCreate', 'MockExpect', 'MockVerify', 'MockCheck'], 'prophecy' => ['ProphecyCreate', 'ProphecyExpect', 'ProphecyVerify'],
    'cake_orm' => ['CakeTable', 'CakeQuery'], 'cake_db' => ['CakeConnection'], 'cake_fixtures' => ['CakeFixture'],
    'autoload' => ['Autoload'], 'setup' => ['Setup'], 'body' => ['Body'], 'teardown' => ['Teardown'],
    'request' => ['Request'], 'http_client' => ['HttpClient'], 'other' => ['Case', 'Other'],
] + BOUNDARIES;

/** Signals whose inclusive time is the max of several nested events, not their sum. */
const BOOT_EVENTS = ['AppRefresh', 'AppBootstrap', 'AppBoot'];

/** Metrics aggregated with max() instead of a sum. */
const PEAK_METRICS = ['peak_template_count' => 1, 'factory_peak_template_count' => 1, 'factory_peak_select_count' => 1, 'max_depth' => 1,
    'max_sleep_ns' => 1, 'max_sql_op_ns' => 1, 'max_wait_ns' => 1, 'peak_mem_bytes' => 1, 'peak_increase_bytes' => 1];

/** Entries kept per signal kind in the report. */
const MAX_PER_SIGNAL = 10;

/** Signals shown by human(). */
const HUMAN_SIGNALS = 3;

/** Outside work below this is never summarized in the terminal. */
const OUTSIDE_MATERIAL_NS = 1_000_000_000;

/** @param list<int> $xs */
function median(array $xs): float
{
    sort($xs, SORT_NUMERIC);
    $n = count($xs);

    return ($xs[intdiv($n, 2)] + $xs[intdiv($n - 1, 2)]) / 2;
}

/**
 * Exposed time of one run of scans [visits, revisited, ns] if the managed set
 * grows steadily. A growing run is a witness, not a proof of complexity.
 * @param list<array{visits:int, revisited:int, ns:int}> $run
 */
function growth(array $run): int
{
    $n = count($run);
    if ($n < 16) {
        return 0;
    }
    $ys = array_column($run, 'visits');
    $q = intdiv($n, 4);
    $first = median(array_slice($ys, 0, $q));
    $last = median(array_slice($ys, -$q));
    if ($last - $first < 16 || $last < 2 * $first) {
        return 0;
    }
    $sum = array_sum($ys);
    if (array_sum(array_column($run, 'revisited')) < .70 * $sum) {
        return 0;
    }
    $mean = $sum / $n;
    $xy = $yy = 0.;
    foreach ($ys as $i => $v) {
        $xy += (2 * $i + 1 - $n) * $v;
        $yy += ($v - $mean) ** 2;
    }
    $xx = $n * ($n * $n - 1) / 3;
    if ($xy <= 0 || $yy <= 0 || $xy * $xy / ($xx * $yy) < .80) {
        return 0;
    }

    return array_sum(array_column($run, 'ns'));
}

/** Splits scans into runs at a collapse of the managed set (a clear) and sums their growth.
 * @param list<array{visits:int, revisited:int, ns:int}> $scans
 */
function growthTime(array $scans): int
{
    $result = 0;
    $part = [];
    $lastVisits = 0;
    foreach ($scans as $s) {
        if ($part && 2 * $s['visits'] < $lastVisits) {
            $result += growth($part);
            $part = [];
        }
        if ($s['visits'] > 0) {
            $part[] = $s;
            $lastVisits = $s['visits'];
        }
    }

    return $result + growth($part);
}

function relative(string $path): string
{
    if (!str_starts_with($path, '/')) {
        return $path;
    }
    $cwd = getcwd();
    if ($cwd === false) {
        return $path;
    }
    $base = $cwd === '/' ? [] : explode('/', substr($cwd, 1));
    $parts = explode('/', substr($path, 1));
    $i = 0;
    while (isset($base[$i], $parts[$i]) && $base[$i] === $parts[$i]) {
        ++$i;
    }
    return str_repeat('../', count($base) - $i) . implode('/', array_slice($parts, $i));
}

/**
 * @param list<string> $fields
 * @return list<int> non-negative integers parsed from trace fields
 */
function ints(array $fields): array
{
    foreach ($fields as $f) {
        if ($f === '' || strlen($f) > 18 || strspn($f, '0123456789') !== strlen($f)) {
            throw new \RuntimeException('Malformed trace number');
        }
    }

    return array_map('intval', $fields);
}

/** @return array<string, string> Layer of each event, built once. */
function eventLayers(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (LAYERS as $layer => $events) {
            foreach ($events as $e) {
                $map[$e] = $layer;
            }
        }
    }

    return $map;
}

/** @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @return array<string, int> exclusive ns per layer, every layer present
 */
function layerTimes(array $groups): array
{
    $layers = array_fill_keys(array_keys(LAYERS), 0);
    $map = eventLayers();
    foreach ($groups as $key => $g) {
        if (isset($map[$key])) {
            $layers[$map[$key]] += $g['exclusive'];
        }
    }
    return $layers;
}

/** @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @return array<string, array{calls:int, inclusive_ns:int}>
 */
function eventTimes(array $groups): array
{
    $events = [];
    foreach ($groups as $key => ['calls' => $calls, 'inclusive' => $inclusive]) {
        $events[$key] = ['calls' => $calls, 'inclusive_ns' => $inclusive];
    }
    return $events;
}

/**
 * Work observed in one process outside TestCase::run. The phases split its
 * wall time by position, not by cause; the layers say what was observed.
 * @param array{int, int, int, int, int, string} $header
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @return array<string, mixed>
 */
function outsideMetrics(array $header, array $groups): array
{
    [$wall, $before, $after, $commands, $maxWait, $site] = $header;
    $layers = layerTimes($groups);
    if (array_sum($layers) !== $wall || $before + $after > $wall || $maxWait > ($groups['Wait']['inclusive'] ?? 0)
        || ($site !== '' && !$maxWait)) {
        throw new \RuntimeException('Unbalanced outside timing');
    }
    $operations = ($groups['Execute']['calls'] ?? 0) + ($groups['Direct']['calls'] ?? 0);
    return ['wall_ns' => $wall, 'before_first_ns' => $before, 'between_ns' => $wall - $before - $after,
        'after_last_ns' => $after, 'layers_ns' => $layers, 'events' => eventTimes($groups), 'sql_ops' => $operations,
        'spawns' => ($groups['Spawn']['calls'] ?? 0) + $commands, 'max_wait_ns' => $maxWait]
        + ($site !== '' ? ['max_wait_site' => relative($site)] : []);
}

/** Count timed calls, not just executions: prepare can block before execute.
 * @param array<string, array{calls:int}> $events
 */
function timedSqlCalls(int $operations, array $events): int
{
    return $operations + ($events['Prepare']['calls'] ?? 0) + ($events['Transaction']['calls'] ?? 0);
}

/**
 * @param array<string, int|string> $case
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @param list<array{visits:int, revisited:int, ns:int}> $scans
 * @param array<string, int|string> $context
 * @return array<string, mixed>
 */
function metrics(array $case, array $groups, array $scans, array $context): array
{
    $layers = layerTimes($groups);
    if (array_sum($layers) !== (int) $case['wall'] || ($groups['Case']['calls'] ?? 0) !== 1) {
        throw new \RuntimeException('Unbalanced timing');
    }
    $visits = array_sum(array_column($scans, 'visits'));
    $clipped = (bool) $case['clipped'];
    if (!$clipped && ($visits !== ($groups['Managed']['calls'] ?? 0) || array_sum(array_column($scans, 'ns')) !== $layers['managed'])) {
        throw new \RuntimeException('Unbalanced scan measurements');
    }
    $growth = $clipped ? 0 : growthTime($scans);
    $events = eventTimes($groups);
    if ($context['selectPeak'] > $context['factoryPeak'] || $context['factoryPeak'] > $case['peak'] || $context['factoryPdo'] > $layers['pdo']) {
        throw new \RuntimeException('Unbalanced factory measurements');
    }

    $operations = ($groups['Execute']['calls'] ?? 0) + ($groups['Direct']['calls'] ?? 0);
    if (isset($context['scenario']) && ($context['scenario'] > $case['setup'] || $context['setupOps'] > $operations
        || $context['setupFlushes'] > ($groups['Flush']['calls'] ?? 0))) {
        throw new \RuntimeException('Unbalanced setup measurements');
    }
    if (isset($context['maxOp'])) {
        $timings = [$context['maxOp'], $context['stalled'], $context['resetPdo']];
        if (max($timings) > $layers['pdo'] || $context['stalls'] > timedSqlCalls($operations, $events)
            || (int) $context['ddl'] + (int) $context['truncates'] > $operations) {
            throw new \RuntimeException('Unbalanced PDO measurements');
        }
    }
    $hasDriver = isset($groups['DBAL']) || isset($groups['Connection']) || isset($groups['CakeConnection']);
    $noPdo = !isset($groups['Prepare']) && !isset($groups['Execute']) && !isset($groups['Direct']);
    return [
        'db_without_pdo_tests' => (int) ($hasDriver && $noPdo),
        'tests' => 1, 'wall_ns' => (int) $case['wall'], 'layers_ns' => $layers, 'setup_ns' => (int) $case['setup'], 'http_ns' => (int) $case['http'],
        'setup_sql_ops' => $context['setupOps'] ?? 0, 'setup_flushes' => $context['setupFlushes'] ?? 0,
        'scans' => count($scans), 'flushes' => $groups['Flush']['calls'] ?? 0, 'visits' => $visits,
        'revisited' => array_sum(array_column($scans, 'revisited')), 'growth_ns' => $growth, 'growth_cases' => (int) ($growth > 0),
        'sql_ops' => $operations, 'sql_template_calls' => (int) $case['sql'],
        'max_sql_op_ns' => $context['maxOp'] ?? 0, 'stalled_sql_ops' => $context['stalls'] ?? 0, 'stalled_sql_ns' => $context['stalled'] ?? 0,
        'ddl_ops' => $context['ddl'] ?? 0, 'truncate_ops' => $context['truncates'] ?? 0, 'reset_pdo_ns' => $context['resetPdo'] ?? 0,
        'sql_distinct_per_case_sum' => (int) $case['sql'] - (int) $case['duplicate'], 'sql_repeats' => (int) $case['duplicate'],
        'peak_template_count' => (int) $case['peak'], 'sleeps' => $groups['Sleep']['calls'] ?? 0,
        'spawns' => ($groups['Spawn']['calls'] ?? 0) + (int) $context['commands'], 'max_sleep_ns' => $context['maxSleep'],
        'mem_retained_bytes' => (int) $context['memoryEnd'] - (int) $context['memoryStart'], 'peak_mem_bytes' => $context['peakEnd'],
        'peak_increase_bytes' => max(0, (int) $context['peakEnd'] - (int) $context['peakStart']), 'gc_collected' => $context['collected'],
        'gc_calls' => $groups['GC']['calls'] ?? 0, 'kernel_inits' => $groups['InitContainer']['calls'] ?? 0,
        'fixtures_inclusive_ns' => [
            'foundry' => $groups['Foundry']['inclusive'] ?? 0, 'alice' => $groups['Alice']['inclusive'] ?? 0,
            'data_fixtures' => $groups['DataFixtures']['inclusive'] ?? 0, 'fixture_convention' => $groups['FixtureConvention']['inclusive'] ?? 0,
        ],
        'events' => $events, 'pest_tests' => (int) $context['pest'],
        'factory_sql_ops' => (int) $context['factoryOps'], 'factory_peak_template_count' => (int) $context['factoryPeak'],
        'factory_peak_select_count' => (int) $context['selectPeak'], 'factory_pdo_ns' => (int) $context['factoryPdo'],
        'factory_hash_ns' => ($groups['FactoryBcrypt']['exclusive'] ?? 0) + ($groups['FactoryArgon']['exclusive'] ?? 0) + ($groups['FactoryHash']['exclusive'] ?? 0),
        'clipped_tests' => (int) $clipped,
    ];
}

/** Adds metrics $m into $target: sums, except peaks which take the maximum.
 * @param array<string, mixed> $target
 * @param array<string, mixed> $m
 */
function add(array &$target, array $m): void
{
    foreach ($m as $k => $v) {
        if (is_array($v)) {
            $target[$k] ??= [];
            add($target[$k], $v);
        } elseif (isset(PEAK_METRICS[$k])) {
            $target[$k] = max($v, $target[$k] ?? 0);
        } else {
            $target[$k] = ($target[$k] ?? 0) + $v;
        }
    }
}

/** Attach case-local evidence before aggregation. Keep class names only on bounded signal entries.
 * @param array<string, mixed> $m
 * @param array<string, array<string, mixed>> $leads
 * @param array{top_level:int, nested:int, max_depth:int, inclusive_ns:int, cascade_ns:int}|null $factory
 * @param array<string, array{top_level:int, nested:int, calls:int, inclusive_ns:int}> $classes
 */
function diagnostics(array &$m, array &$leads, ?array $factory, array $classes): void
{
    if (isset($leads['lazy_loading'])) {
        $calls = ($m['events']['LazyLoad']['calls'] ?? 0) + ($m['events']['DoctrineLazyLoad']['calls'] ?? 0);
        if (!$calls || $leads['lazy_loading']['exposed_ns'] > $m['wall_ns']) {
            throw new \RuntimeException('Unbalanced lazy loading');
        }
        $leads['lazy_loading']['calls'] = $calls;
    }
    $readTime = ($leads['body_repeated_reads']['exposed_ns'] ?? 0) + ($leads['request_repeated_reads']['exposed_ns'] ?? 0);
    if (array_sum(array_column($leads, 'sql_ops')) + $m['factory_sql_ops'] > $m['sql_ops']
        || $readTime + $m['factory_pdo_ns'] > $m['layers_ns']['pdo']) {
        throw new \RuntimeException('Unbalanced scoped reads');
    }
    if ($factory !== null) {
        $top = $factory['top_level'];
        $nested = $factory['nested'];
        $depth = $factory['max_depth'];
        if (!$top || !$depth || $depth > $nested + 1 || ($depth === 1) !== ($nested === 0)
            || $factory['cascade_ns'] > $factory['inclusive_ns'] || $factory['inclusive_ns'] > $m['wall_ns']) {
            throw new \RuntimeException('Unbalanced factory profile');
        }
        if ($nested && !$m['clipped_tests'] && ($top !== array_sum(array_column($classes, 'top_level'))
            || $nested !== array_sum(array_column($classes, 'nested')))) {
            throw new \RuntimeException('Unbalanced factory classes');
        }
        $counts = ['top_level' => $top, 'nested' => $nested, 'calls' => $top + $nested];
        $m['factory_profile'] = $counts + $factory;
        // Two hidden calls: a chain of at least three, or repeated children.
        if ($nested >= 2) {
            $leads['factory_cascade'] = $counts + ['max_depth' => $depth, 'exposed_ns' => $factory['cascade_ns'], 'by_class' => $classes];
        }
    }
    if ($m['clipped_tests']) {
        // Infrastructure timings are independent of ORM and factory counter limits.
        $leads = array_intersect_key($leads, BOUNDARIES);
    }
}

/**
 * @param list<string> $fields Site, nested sleep, then evidence specific to this boundary.
 * @return array<string, int|string>
 */
function boundaryLead(string $kind, int $calls, int $inclusive, int $wall, array $fields): array
{
    $site = array_shift($fields);
    $extras = ints($fields);
    $expected = ['redis' => 2, 'outbound_http' => 4][$kind] ?? 1;
    if (!$calls || $site === null || count($extras) !== $expected) {
        throw new \RuntimeException('Malformed boundary evidence');
    }
    $sleep = array_shift($extras);
    if ($sleep > $inclusive) {
        throw new \RuntimeException('Unbalanced boundary sleep');
    }
    $lead = ['calls' => $calls, 'first_site' => relative($site), 'nested_sleep_ns' => $sleep];
    if ($kind === 'redis') {
        [$sweeps] = array_pad($extras, 1, 0);
        if ($sweeps > $calls) {
            throw new \RuntimeException('Unbalanced Redis measurements');
        }
        $lead['flush_or_keys_ops'] = $sweeps;
    } elseif ($kind === 'outbound_http') {
        // Multi-cURL waits and retry back-off happen between transport calls, never inside them.
        [$wait, $retries, $backoff] = array_pad($extras, 3, 0);
        if ($backoff < $retries * RETRY_SLEEP_NS || ($retries === 0) !== ($backoff === 0)) {
            throw new \RuntimeException('Unbalanced retry measurements');
        }
        $lead += ['multi_wait_ns' => $wait, 'retry_sleeps' => $retries, 'retry_sleep_ns' => $backoff];
        $inclusive += $wait + $backoff;
    }
    if ($inclusive > $wall) {
        throw new \RuntimeException('Unbalanced boundary timing');
    }

    return $lead + ['exposed_ns' => $inclusive];
}

/**
 * Keep ties in case order.
 * @param list<array<string, mixed>> $entries
 * @return list<array<string, mixed>>
 */
function ranked(array $entries, string $by = 'exposed_ns'): array
{
    usort($entries, static fn(array $a, array $b): int => $b[$by] <=> $a[$by]);
    return array_slice($entries, 0, MAX_PER_SIGNAL);
}

/**
 * Records are complete lines, and each case ends with its own "." line. A
 * process that dies mid-write leaves at most one unterminated line and one
 * unfinished record; both are dropped, the completed cases are kept.
 * @param resource $fp The reader owns this stream and closes it on every exit.
 * @param-out bool $ended Whether the trace reached its footer.
 * @param FixtureSeries|null $fixtures A series shared across processes; the caller finishes it.
 * @return array<string, mixed>
 */
function readTrace($fp, float $minMs, ?bool &$ended = null, bool $allowEmpty = false, ?FixtureSeries $fixtures = null): array
{
    if (!is_finite($minMs) || $minMs < 0) {
        fclose($fp);
        throw new \InvalidArgumentException('min_ms must be a finite number >= 0');
    }
    $minNs = $minMs * 1e6;
    $files = $total = $signals = $groups = $scans = $slowest = $excluded = $leads = [];
    $case = $context = $factory = $outside = $outsideHeader = null;
    $classes = [];
    $memory = new MemorySeries();
    $shared = $fixtures !== null;
    $fixtures ??= new FixtureSeries();
    $done = false;
    $index = $invalid = 0;
    try {
        while (($line = fgets($fp)) !== false && str_ends_with($line, "\n")) {
            if ($done) {
                throw new \RuntimeException('Data after footer');
            }
            $row = explode("\t", rtrim($line, "\r\n"));
            $type = array_shift($row);
            $n = count($row);
            // The outside block closes the trace: only its rows, then the footer.
            if (($outsideHeader !== null && $type !== 'G' && $type !== '.') || ($outside !== null && $type !== 'END')) {
                throw new \RuntimeException('Malformed outside block');
            }
            switch ($type) {
                case 'I':
                    if ($case === null && $n === 3 && in_array($row[0], ['fiber', 'depth', 'stack', 'aborted', 'process_isolation'], true)) {
                        [$reason, $path, $method] = $row;
                        ++$index;
                        if (++$invalid <= MAX_PER_SIGNAL) {
                            $excluded[] = ['case_index' => $index, 'file' => relative($path), 'method' => $method, 'reason' => $reason];
                        }
                        continue 2;
                    }
                    break;
                case 'T':
                    if ($case === null && $n === 11 && in_array($row[1], ['0', '1'], true)) {
                        [$wall, $clipped, $sql, $duplicate, $peak, $setup, $http] = ints(array_slice($row, 0, 7));
                        [$file, $class, $method, $sleepSite] = array_slice($row, 7);
                        $case = compact('wall', 'clipped', 'sql', 'duplicate', 'peak', 'setup', 'http', 'file', 'class', 'method', 'sleepSite');
                        $groups = $scans = $leads = $classes = [];
                        $factory = null;
                        ++$index;
                        continue 2;
                    }
                    break;
                case 'X':
                    if ($case !== null && $context === null && $n === 7 && in_array($row[0], ['0', '1'], true)) {
                        [$pest, $factoryOps, $factoryPeak, $selectPeak, $factoryPdo] = ints(array_slice($row, 0, 5));
                        [$hashSite, $factoryHashSite] = array_slice($row, 5);
                        $context = compact('pest', 'factoryOps', 'factoryPeak', 'selectPeak', 'factoryPdo', 'hashSite', 'factoryHashSite');
                        continue 2;
                    }
                    break;
                case 'M':
                    if ($context !== null && $n === 9 && !isset($context['memoryStart']) && in_array($row[6], ['0', '1'], true)) {
                        [$memoryStart, $memoryEnd, $peakStart, $peakEnd, $collected, $maxSleep, $interleaved, $commands] = ints(array_slice($row, 0, 8));
                        $context += compact('memoryStart', 'memoryEnd', 'peakStart', 'peakEnd', 'collected', 'maxSleep', 'interleaved', 'commands');
                        $context['processSite'] = $row[8];
                        continue 2;
                    }
                    break;
                case 'A':
                    if ($context !== null && $n === 5 && !isset($context['setupOps'])) {
                        [$setupOps, $setupFlushes, $setupBuilds, $setupLoads, $scenario] = ints($row);
                        $context += compact('setupOps', 'setupFlushes', 'setupBuilds', 'setupLoads', 'scenario');
                        continue 2;
                    }
                    break;
                case 'D':
                    if ($context !== null && $n === 8 && !isset($context['maxOp'])) {
                        [$maxOp, $stalls, $stalled, $ddl, $truncates, $resetPdo] = ints(array_slice($row, 0, 6));
                        if (($maxOp >= STALL_NS) !== ($stalls > 0) || $stalled < $stalls * STALL_NS
                            || $stalled > $maxOp * $stalls || ($stalls && $stalled < $maxOp)) {
                            throw new \RuntimeException('Inconsistent SQL stall timings');
                        }
                        [$stallSite, $resetSite] = array_slice($row, 6);
                        $context += compact('maxOp', 'stalls', 'stalled', 'ddl', 'truncates', 'resetPdo', 'stallSite', 'resetSite');
                        continue 2;
                    }
                    break;
                case 'R':
                    if ($case !== null && $context !== null && $n === 5 && in_array($row[0], ['request', 'body'], true)) {
                        $scope = $row[0];
                        $kind = $scope . '_repeated_reads';
                        [$peak, $ops, $pdo] = ints(array_slice($row, 1, 3));
                        if (isset($leads[$kind]) || $peak < 5 || $peak > $case['peak']) {
                            throw new \RuntimeException('Invalid scoped reads');
                        }
                        $leads[$kind] = ['scope' => $scope, 'peak_select_count' => $peak, 'sql_ops' => $ops,
                            'exposed_ns' => $pdo, 'first_site' => relative($row[4])];
                        continue 2;
                    }
                    break;
                case 'L':
                    if ($context !== null && $n === 2 && !isset($leads['lazy_loading'])) {
                        [$lazy] = ints([$row[0]]);
                        $leads['lazy_loading'] = ['exposed_ns' => $lazy, 'first_site' => relative($row[1])];
                        continue 2;
                    }
                    break;
                case 'F':
                    if ($context !== null && $factory === null && $n === 5) {
                        [$top, $nested, $depth, $time, $cascade] = ints($row);
                        $factory = ['top_level' => $top, 'nested' => $nested, 'max_depth' => $depth,
                            'inclusive_ns' => $time, 'cascade_ns' => $cascade];
                        continue 2;
                    }
                    break;
                case 'C':
                    if ($context !== null && $factory !== null && $factory['nested'] && $n === 4 && count($classes) < 64
                        && $row[0] !== '' && !isset($classes[$row[0]])) {
                        [$top, $nested, $time] = ints(array_slice($row, 1));
                        if ($time > $factory['inclusive_ns'] || !$top && !$nested) {
                            throw new \RuntimeException('Invalid factory class measurements');
                        }
                        $classes[$row[0]] = ['top_level' => $top, 'nested' => $nested, 'calls' => $top + $nested, 'inclusive_ns' => $time];
                        continue 2;
                    }
                    break;
                case 'G':
                    if ($outsideHeader !== null && $n === 4 && isset(eventLayers()[$row[0]]) && !isset($groups[$row[0]])) {
                        [$calls, $exclusive, $inclusive] = ints(array_slice($row, 1));
                        $groups[$row[0]] = compact('calls', 'exclusive', 'inclusive');
                        continue 2;
                    }
                    if ($case !== null && $context !== null && $n >= 4 && !isset($groups[$row[0]])) {
                        $layer = eventLayers()[$row[0]] ?? null;
                        if ($layer === null) {
                            break;
                        }
                        [$calls, $exclusive, $inclusive] = ints(array_slice($row, 1, 3));
                        if (isset(BOUNDARIES[$layer])) {
                            $leads[$layer] = boundaryLead($layer, $calls, $inclusive, $case['wall'], array_slice($row, 4));
                        } elseif ($n !== 4) {
                            break;
                        }
                        $groups[$row[0]] = compact('calls', 'exclusive', 'inclusive');
                        continue 2;
                    }
                    break;
                case 'S':
                    if ($context !== null && $n === 3) {
                        [$visits, $revisited, $ns] = ints($row);
                        $scans[] = compact('visits', 'revisited', 'ns');
                        continue 2;
                    }
                    break;
                case 'O':
                    if ($case === null && $outside === null && $outsideHeader === null && $n === 6) {
                        $outsideHeader = [...ints(array_slice($row, 0, 5)), $row[5]];
                        $groups = [];
                        continue 2;
                    }
                    break;
                case '.':
                    if ($outsideHeader !== null && $n === 0) {
                        /** @var array{int, int, int, int, int, string} $outsideHeader */
                        $outside = outsideMetrics($outsideHeader, $groups);
                        $outsideHeader = null;
                        continue 2;
                    }
                    break;
                case 'END':
                    if ($case === null && $outsideHeader === null && $line === "END\n") {
                        $done = true;
                        continue 2;
                    }
                    break;
            }
            if ($type !== '.' || $n !== 0 || $case === null || $context === null) {
                throw new \RuntimeException('Malformed or unbalanced trace');
            }

            if (!isset($context['memoryStart'])) {
                throw new \RuntimeException('Missing runtime measurements; rebuild the native module.');
            }
            $m = metrics($case, $groups, $scans, $context);
            if ($leads || $factory !== null) {
                diagnostics($m, $leads, $factory, $classes);
            }
            $file = relative($case['file']);
            $identity = ['file' => $file, 'method' => $case['method'], 'case_index' => $index];
            $slowest[] = $identity + ['wall_ns' => $case['wall']];
            if (count($slowest) >= 2 * MAX_PER_SIGNAL) {
                $slowest = ranked($slowest, 'wall_ns');
            }
            $files[$file] ??= [];
            add($files[$file], $m);
            add($total, $m);
            $context['sleepSite'] = $case['sleepSite'];
            if (isset($context['maxOp']) || $m['layers_ns']['profiler']) {
                databaseSignals($m, $context, $leads);
            }
            suiteSignals($m, $scans, $leads);
            if (isset($context['setupOps'])) {
                $fixtures->observe($identity, $case['class'], $m, $context);
            }
            $memory->observe($identity, $m, $leads, $minNs);
            caseSignals($signals, $identity, $m, $groups, $context, $leads, $minNs);
            $case = $context = null;
        }
    } finally {
        fclose($fp);
    }
    $ended = $done;
    if (!$index) {
        if ($allowEmpty) {
            return [];
        }
        throw new \RuntimeException('No test cases observed. Check filters and runner startup.');
    }
    // Even an entirely excluded selection must explain what happened.
    $total['invalid_tests'] = $invalid;
    $total += ['tests' => 0, 'wall_ns' => 0, 'layers_ns' => [], 'clipped_tests' => 0, 'db_without_pdo_tests' => 0];
    $memory->finish($signals, $minNs);
    if (!$shared) {
        $fixtures->finish($signals, $minNs);
    }
    foreach ($signals as $kind => $entries) {
        $signals[$kind] = ranked($entries);
    }
    uasort($files, static fn(array $a, array $b): int => $b['wall_ns'] <=> $a['wall_ns']);

    return [
        'schema' => SCHEMA, 'php' => PHP_VERSION, 'min_ms' => $minMs,
        'scope' => 'TestCase::run in the serial runner process',
        'slowest' => ranked($slowest, 'wall_ns'), 'excluded' => $excluded,
        'totals' => $total, 'files' => $files, 'signals' => $signals,
    ] + ($outside !== null ? ['outside' => $outside] : []);
}

/** Show work outside cases only when it is a material share of the observed time.
 * @param array<string, mixed> $outside
 */
function humanOutside(array $outside, int $cases, bool $workers): void
{
    $wall = $outside['wall_ns'];
    if ($wall < OUTSIDE_MATERIAL_NS || 10 * $wall < $wall + $cases) {
        return;
    }
    printf("Outside cases: %.3f s (%.1f%% of observed time%s): %.3f s before the first, %.3f s between, %.3f s after the last\n",
        $wall / 1e9, 100 * $wall / ($wall + $cases), $workers ? ', summed across processes' : '',
        $outside['before_first_ns'] / 1e9, $outside['between_ns'] / 1e9, $outside['after_last_ns'] / 1e9);
    $layers = array_filter($outside['layers_ns']);
    arsort($layers);
    foreach (array_slice($layers, 0, 3, true) as $k => $v) {
        $note = '';
        if ($k === 'process' && $outside['spawns']) {
            $site = isset($outside['max_wait_site']) ? "; slowest wait {$outside['max_wait_site']}" : '';
            $note = "  ({$outside['spawns']} spawn(s)$site)";
        }
        printf("  %-18s %8.3f s %5.1f%%%s\n", $k, $v / 1e9, 100 * $v / $wall, $note);
    }
}

/** @param array<string, mixed> $doc */
function human(array $doc): void
{
    $a = $doc['totals'];
    $time = $a['wall_ns'];
    $layers = array_filter($a['layers_ns']);
    arsort($layers);
    printf("\nDawdle | %d %s | %.3f s in cases | %.3f s runner | exit %d\n",
        $a['tests'], $a['tests'] === 1 ? 'case' : 'cases', $time / 1e9, $doc['runner_ns'] / 1e9, $doc['runner_exit']);
    if (isset($doc['workers'])) {
        printf("%d observed test process(es); case times are summed across processes.\n", $doc['workers']);
    }
    if ($doc['partial']) {
        printf("WARNING: partial report; %d test process(es) stopped before finishing. Only cases completed before then are included.\n",
            $doc['incomplete_processes']);
    }
    if ($a['invalid_tests']) {
        printf("WARNING: partial report; %d invalid case(s) excluded.\n", $a['invalid_tests']);
        foreach ($doc['excluded'] as $x) {
            $reason = match ($x['reason']) {
                'process_isolation' => 'separate process; add --process-isolation after the runner to profile it',
                'fiber' => 'Fiber switch; only serial calls can be timed',
                'depth' => 'more than 2048 nested observed calls',
                'aborted' => 'runner stopped before case completion',
                default => 'unbalanced call stack',
            };
            printf("  #%d %s::%s (%s)\n", $x['case_index'], $x['file'], $x['method'], $reason);
        }
        if ($a['invalid_tests'] > count($doc['excluded'])) {
            printf("  +%d more excluded case(s).\n", $a['invalid_tests'] - count($doc['excluded']));
        }
        if (!$a['tests']) {
            return;
        }
    }
    if ($a['db_without_pdo_tests']) {
        printf("WARNING: database activity without PDO statements in %d case(s); non-PDO queries are not counted.\n",
            $a['db_without_pdo_tests']);
    }
    foreach (array_slice($layers, 0, 5, true) as $k => $v) {
        printf("  %-18s %8.3f s %5.1f%%\n", $k, $v / 1e9, 100 * $v / max(1, $time));
    }
    if ($a['clipped_tests']) {
        printf("WARNING: counters clipped for %d case(s); growth, scoped reads, lazy loading, factory cascades and suite patterns are excluded there.\n", $a['clipped_tests']);
    }
    if (isset($doc['outside'])) {
        humanOutside($doc['outside'], $time, isset($doc['workers']));
    }

    echo "Slowest tests:\n";
    foreach (array_slice($doc['slowest'], 0, 3) as $x) {
        printf("  %8.3f s  %s::%s (#%d)\n", $x['wall_ns'] / 1e9, $x['file'], $x['method'], $x['case_index']);
    }

    $top = [];
    foreach ($doc['signals'] as $kind => $entries) {
        if ($entries) {
            $top[] = [$kind, $entries[0]];
        }
    }
    if (!$top) {
        printf("No signal above %s ms.\n", rtrim(rtrim(number_format($doc['min_ms'], 3, '.', ''), '0'), '.') ?: '0');
        return;
    }
    usort($top, static fn(array $x, array $y): int => $y[1]['exposed_ns'] <=> $x[1]['exposed_ns']);
    echo "Investigate (overlapping exposure, not savings):\n";
    foreach (array_slice($top, 0, HUMAN_SIGNALS) as [$kind, $x]) {
        $site = $x['first_site'] ?? $x['first_nonfactory_hash_site'] ?? null;
        $counts = '';
        if (isset(BOUNDARIES[$kind])) {
            $label = $x['calls'] === 1 ? 'call' : 'calls';
            $sweeps = $kind === 'redis' ? ", {$x['flush_or_keys_ops']} flush/keys" : '';
            $retries = $kind === 'outbound_http' && $x['retry_sleeps'] ? ", {$x['retry_sleeps']} retry sleep(s)" : '';
            $counts = " ({$x['calls']} $label$sweeps$retries)";
        }
        printf("  %s %.3f s%s  %s::%s%s\n    %s\n", $kind, $x['exposed_ns'] / 1e9, $counts, $x['file'], $x['method'],
            $site !== null ? " ($site)" : '', tip($kind, $x));
    }
    if (count($top) > HUMAN_SIGNALS) {
        printf("  +%d more signal kind(s) in the JSON report.\n", count($top) - HUMAN_SIGNALS);
    }
}
