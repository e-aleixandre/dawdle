<?php
declare(strict_types=1);

namespace Dawdle;

/**
 * Report builder. Reads process traces written by the extension and
 * builds the dawdle/2 report. Loaded by the CLI via require; it has no side effects.
 */

require __DIR__ . '/findings.php';
require __DIR__ . '/evidence.php';
require __DIR__ . '/suite.php';

const VERSION = '0.10.0';

const SCHEMA = 'dawdle/2';

/** Per-operation stall threshold, mirrored by STALL_NS in the native probe. */
const STALL_NS = 250_000_000;

/** Factory classes profiled per case, mirrored by MAX_FACTORIES. */
const MAX_FACTORIES = 64;

/** Identical SELECTs in one scope that make a lead, mirrored by REPEATED_READS. */
const REPEATED_READS = 5;

/** Independent top-level builds in one case, not the number of rows a batch produces. */
const FACTORY_LOOP_BUILDS = 20;

/** Shortest library sleep that can count as retry back-off, mirrored by RETRY_SLEEP_NS. */
const RETRY_SLEEP_NS = 1_000_000;

/** Bounded tables a case can overflow, mirrored by enum clip, and their names in clipped_limits. */
const CLIP_SQL = 1;
const CLIP_SCANS = 2;
const CLIP_FACTORIES = 4;
const CLIP_HOOKS = 8;
const CLIP_GC = 16;
const CLIP_LIMITS = [CLIP_SQL => 'sql_templates', CLIP_SCANS => 'managed_scans', CLIP_FACTORIES => 'factory_classes',
    CLIP_HOOKS => 'lifecycle_hooks', CLIP_GC => 'gc_callers'];

/** Boundary layers whose calls are located by their caller site. */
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
    'kernel' => ['Kernel', 'InitContainer', 'Container', 'Compile', 'BuildContainer'], 'foundry' => ['Foundry'], 'alice' => ['Alice'],
    'data_fixtures' => ['DataFixtures'], 'fixture_convention' => ['FixtureConvention'], 'sleep' => ['Sleep'],
    'process' => ['Wait', 'Poll', 'Spawn'], 'gc' => ['GC'],
    'hasher' => ['Hasher', 'LaravelHash', 'Bcrypt', 'Argon', 'PasswordHash', 'PasswordVerify', 'FactoryBcrypt', 'FactoryArgon', 'FactoryHash'],
    'twig' => ['Twig'], 'framework' => ['Serializer', 'Validator', 'Messenger'],
    'laravel_app' => ['AppRefresh', 'AppBootstrap', 'AppBoot', 'ConfigReload', 'RouteReload'],
    'database_reset' => ['LazyRefresh', 'RefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation', 'DatabaseTransactions', 'MigrateFresh', 'Migrate', 'Rollback', 'SchemaLoad',
        'SchemaTool', 'OrmPurge', 'DoctrineMigrate', 'FoundryReset'],
    'eloquent' => ['EloquentModel', 'EloquentBuilder', 'LazyLoad'], 'connection' => ['Connection', 'QueryEvent'],
    'factory' => ['Factory', 'FactoryItem'], 'faker' => ['Faker'],
    'mockery' => ['MockCreate', 'MockExpect', 'MockVerify', 'MockCheck'], 'prophecy' => ['ProphecyCreate', 'ProphecyExpect', 'ProphecyVerify'],
    'cake_orm' => ['CakeTable', 'CakeQuery'], 'cake_db' => ['CakeConnection'], 'cake_fixtures' => ['CakeFixture'],
    'autoload' => ['Autoload'], 'setup' => ['Setup'], 'body' => ['Body'], 'teardown' => ['Teardown'],
    'request' => ['Request'], 'http_client' => ['HttpClient'], 'other' => ['Case', 'Other'],
    'outbound_http' => ['OutboundHttp', 'HttpWait'],
] + BOUNDARIES;

/** Metrics aggregated with max() instead of a sum. */
const PEAK_METRICS = ['peak_template_count' => 1, 'factory_peak_template_count' => 1, 'factory_peak_select_count' => 1, 'max_depth' => 1,
    'max_sleep_ns' => 1, 'max_sql_op_ns' => 1, 'max_wait_ns' => 1, 'peak_mem_bytes' => 1, 'peak_increase_bytes' => 1];

/** CPU time of PHP and of the child processes it waited for: both are there, or neither was measured. */
const CPU_METRICS = ['cpu_ns', 'child_cpu_ns'];

/** Slowest and excluded cases listed in the report. */
const MAX_LISTED = 10;

/** A database driver as the extension names it: a PDO DSN scheme, or mysqli. */
const DRIVER_NAME = '/^[a-z0-9_]{1,16}$/D';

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
 * A call site from its two trace fields: the application caller and the
 * vendor packages it went through, innermost first. Unknown parts are absent.
 * @return array{site?: string, packages?: list<string>}
 */
function location(string $where, string $packages): array
{
    $location = $where !== '' ? ['site' => relative($where)] : [];
    if ($packages !== '') {
        $names = explode(' ', $packages);
        foreach ($names as $name) {
            if (!preg_match('~^[^/\s]+/[^/\s]+$~D', $name)) {
                throw new \RuntimeException('Malformed package name');
            }
        }
        $location['packages'] = $names;
    }
    return $location;
}

/**
 * Password hashing in one scope: its site, then bcrypt's highest cost and
 * Argon2's highest time_cost, each 0 when no call showed one.
 * @param list<string> $row
 * @return array<string, mixed>
 */
function hashingScope(array $row, int $at): array
{
    [$cost, $timeCost] = ints(array_slice($row, $at + 2, 2));
    if ($cost && ($cost < 4 || $cost > 31)) {
        throw new \RuntimeException('Invalid bcrypt cost');
    }
    return location($row[$at], $row[$at + 1]) + array_filter(['max_cost' => $cost, 'max_time_cost' => $timeCost]);
}

/**
 * @param list<string> $fields
 * @return list<int> non-negative integers parsed from trace fields
 */
function ints(array $fields): array
{
    // One match per record, not one check per field: this runs for every trace row.
    // Fields come from a tab split, so a tab cannot hide inside one.
    if ($fields && !preg_match('/^\d{1,18}(?:\t\d{1,18})*+$/D', implode("\t", $fields))) {
        throw new \RuntimeException('Malformed trace number');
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
 * @param array{int, int, int, int, int, string, string} $header
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @return array<string, mixed>
 */
function outsideMetrics(array $header, array $groups): array
{
    [$wall, $before, $after, $commands, $maxWait, $site, $packages] = $header;
    $layers = layerTimes($groups);
    if (array_sum($layers) !== $wall || $before + $after > $wall || $maxWait > ($groups['Wait']['inclusive'] ?? 0)
        || (($site !== '' || $packages !== '') && !$maxWait)) {
        throw new \RuntimeException('Unbalanced outside timing');
    }
    $operations = ($groups['Execute']['calls'] ?? 0) + ($groups['Direct']['calls'] ?? 0);
    $wait = location($site, $packages);
    return ['wall_ns' => $wall, 'before_first_ns' => $before, 'between_ns' => $wall - $before - $after,
        'after_last_ns' => $after, 'layers_ns' => $layers, 'events' => eventTimes($groups), 'sql_ops' => $operations,
        'spawns' => ($groups['Spawn']['calls'] ?? 0) + $commands, 'max_wait_ns' => $maxWait]
        + (isset($wait['site']) ? ['max_wait_site' => $wait['site']] : [])
        + (isset($wait['packages']) ? ['max_wait_packages' => $wait['packages']] : []);
}

/** Count timed calls, not just executions: prepare can block before execute.
 * @param array<string, array{calls:int}> $events
 */
function timedSqlCalls(int $operations, array $events): int
{
    return $operations + ($events['Prepare']['calls'] ?? 0) + ($events['Transaction']['calls'] ?? 0);
}

/** Whether a case's counts that depend on one bounded table are lower bounds.
 * @param array<string, mixed> $m Metrics of one case.
 */
function clipped(array $m, int $limit): bool
{
    return isset($m['clipped_limits'][CLIP_LIMITS[$limit]]);
}

/**
 * @param array<string, mixed> $case
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @param list<array{visits:int, revisited:int, ns:int}> $scans
 * @param array<string, mixed> $context
 * @return array<string, mixed>
 */
function metrics(array $case, array $groups, array $scans, array $context): array
{
    $layers = layerTimes($groups);
    if (array_sum($layers) !== (int) $case['wall'] || ($groups['Case']['calls'] ?? 0) !== 1) {
        throw new \RuntimeException('Unbalanced timing');
    }
    $visits = array_sum(array_column($scans, 'visits'));
    $limits = [];
    foreach (CLIP_LIMITS as $bit => $limit) {
        if ($case['clipped'] & $bit) {
            $limits[$limit] = 1;
        }
    }
    $scansClipped = isset($limits[CLIP_LIMITS[CLIP_SCANS]]);
    if (!$scansClipped && ($visits !== ($groups['Managed']['calls'] ?? 0) || array_sum(array_column($scans, 'ns')) !== $layers['managed'] + $layers['scan_other'])) {
        throw new \RuntimeException('Unbalanced scan measurements; rebuild the native module.');
    }
    $growth = $scansClipped ? 0 : growthTime($scans);
    $events = eventTimes($groups);
    if ($context['selectPeak'] > $context['factoryPeak'] || $context['factoryPeak'] > $case['peak'] || $context['factoryPdo'] > $layers['pdo']) {
        throw new \RuntimeException('Unbalanced factory measurements');
    }

    $operations = ($groups['Execute']['calls'] ?? 0) + ($groups['Direct']['calls'] ?? 0);
    if (isset($context['scenario']) && ($context['scenario'] > $case['setup'] || $context['setupSleep'] > $context['scenario']
        || $context['setupOps'] > $operations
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
        'tests' => 1, 'wall_ns' => (int) $case['wall'], ...$context['cpu'],
        'layers_ns' => $layers, 'setup_ns' => (int) $case['setup'], 'http_ns' => (int) $case['http'],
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
        'gc_calls' => $groups['GC']['calls'] ?? 0, 'explicit_gc_calls' => $context['gcCalls'] ?? 0,
        'explicit_gc_ns' => $context['gcTime'] ?? 0, 'kernel_inits' => $groups['InitContainer']['calls'] ?? 0,
        'fixtures_inclusive_ns' => [
            'foundry' => $groups['Foundry']['inclusive'] ?? 0, 'alice' => $groups['Alice']['inclusive'] ?? 0,
            'data_fixtures' => $groups['DataFixtures']['inclusive'] ?? 0, 'fixture_convention' => $groups['FixtureConvention']['inclusive'] ?? 0,
        ],
        'events' => $events, 'pest_tests' => (int) $context['pest'],
        'factory_sql_ops' => (int) $context['factoryOps'], 'factory_peak_template_count' => (int) $context['factoryPeak'],
        'factory_peak_select_count' => (int) $context['selectPeak'], 'factory_pdo_ns' => (int) $context['factoryPdo'],
        'factory_hash_ns' => ($groups['FactoryBcrypt']['exclusive'] ?? 0) + ($groups['FactoryArgon']['exclusive'] ?? 0) + ($groups['FactoryHash']['exclusive'] ?? 0),
        'clipped_tests' => (int) ($limits !== []),
    ] + ($limits !== [] ? ['clipped_limits' => $limits] : []);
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

/** A sum without the CPU of some of its cases would pass for the whole one: leave it out.
 * @param array<string, mixed> $metrics
 * @return array<string, mixed>
 */
function withoutCpu(array $metrics): array
{
    return array_diff_key($metrics, array_flip(CPU_METRICS));
}

/** Attach case-local evidence before aggregation. Keep class names only on bounded finding examples.
 * @param array<string, mixed> $m
 * @param array<string, array<string, mixed>> $leads
 * @param array{top_level:int, nested:int, max_depth:int, inclusive_ns:int, cascade_ns:int, cascade_scan_ns:int}|null $factory
 * @param array<string, array{top_level:int, nested:int, calls:int, inclusive_ns:int, nested_ns:int, cascade_ns:int}> $classes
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
    $readTime = ($leads['body_reads']['exposed_ns'] ?? 0) + ($leads['request_reads']['exposed_ns'] ?? 0);
    if (array_sum(array_column($leads, 'sql_ops')) + $m['factory_sql_ops'] > $m['sql_ops']
        || $readTime + $m['factory_pdo_ns'] > $m['layers_ns']['pdo']) {
        throw new \RuntimeException('Unbalanced scoped reads');
    }
    if ($factory !== null) {
        $top = $factory['top_level'];
        $nested = $factory['nested'];
        $depth = $factory['max_depth'];
        if (!$top || !$depth || $depth > $nested + 1 || ($depth === 1) !== ($nested === 0)
            || $factory['cascade_ns'] > $factory['inclusive_ns'] || $factory['inclusive_ns'] > $m['wall_ns']
            || $factory['cascade_scan_ns'] > min($factory['cascade_ns'], $m['layers_ns']['managed'] + $m['layers_ns']['scan_other'])) {
            throw new \RuntimeException('Unbalanced factory profile');
        }
        if ($nested && !clipped($m, CLIP_FACTORIES) && ($top !== array_sum(array_column($classes, 'top_level'))
            || $nested !== array_sum(array_column($classes, 'nested'))
            || $factory['cascade_ns'] !== array_sum(array_column($classes, 'cascade_ns')))) {
            throw new \RuntimeException('Unbalanced factory classes');
        }
        $counts = ['top_level' => $top, 'nested' => $nested, 'calls' => $top + $nested];
        $m['factory_profile'] = $counts + $factory;
        // Two hidden calls: a chain of at least three, or repeated children. A clipped class table cannot name the root.
        if ($nested >= 2 && !clipped($m, CLIP_FACTORIES)) {
            // The root is the class whose own builds spent the most time building others, not the heaviest flat build.
            $roots = array_filter($classes, static fn(array $c): bool => $c['cascade_ns'] > 0);
            uasort($roots, static fn(array $a, array $b): int => $b['cascade_ns'] <=> $a['cascade_ns']);
            $leads['factory_cascade'] = ['factory' => (string) (array_key_first($roots) ?? '<unknown>')] + $counts
                + ['max_depth' => $depth, 'exposed_ns' => $factory['cascade_ns'], 'nested_scan_ns' => $factory['cascade_scan_ns'],
                    'by_class' => array_map(static fn(array $c): array => array_diff_key($c, ['cascade_ns' => true]), $classes)];
        }
        // The heaviest class built for other factories and built again in the same case, by the test or by another
        // factory: one instance could serve them all. A class built only once, for one factory, is not shared.
        if ($nested >= 1 && !clipped($m, CLIP_FACTORIES)) {
            $children = array_filter($classes, static fn(array $c): bool => $c['nested_ns'] > 0 && $c['top_level'] + $c['nested'] >= 2);
            unset($children['<anonymous>']);
            uasort($children, static fn(array $a, array $b): int => $b['nested_ns'] <=> $a['nested_ns']);
            $child = array_key_first($children);
            if ($child !== null) {
                $leads['shared_child_factory'] = ['scope' => 'child', 'factory' => (string) $child,
                    'exposed_ns' => $children[$child]['nested_ns'], 'nested' => $children[$child]['nested']];
            }
        }
        // Below the cascade threshold at most one root has a child. Exclude that root and all its time.
        $flat = $top - $nested;
        if ($nested < 2 && $flat >= FACTORY_LOOP_BUILDS) {
            $leads['factory_loop'] = ['exposed_ns' => $factory['inclusive_ns'] - $factory['cascade_ns'],
                'calls' => $flat, 'max_builds' => $flat];
        }
    }
    if (clipped($m, CLIP_SQL)) {
        // Statements past the template table are not counted: a scoped read count is only a lower bound.
        unset($leads['request_reads'], $leads['body_reads']);
    }
}

/**
 * One hook of a case: scope, site, then its net, own, sleep, hashing and manual reset time, statements and unused flag.
 * @param list<string> $row
 * @return array<string, mixed>
 */
function lifecycleRow(array $row, int $wall): array
{
    [$scope, $site] = $row;
    [$net, $own, $sleep, $hash, $reset, $ops, $unused] = ints(array_slice($row, 2));
    if (!in_array($scope, ['setup', 'teardown'], true) || $site === '' || $unused > 1 || !$net || $own + $sleep + $hash + $reset > $net
        || $net > $wall || ($unused && ($scope !== 'setup' || !$ops))) {
        throw new \RuntimeException('Invalid lifecycle hook measurements');
    }
    return ['scope' => $scope] + location($site, '') + ['exposed_ns' => $net, 'phase_ns' => $own, 'nested_sleep_ns' => $sleep,
        'nested_hash_ns' => $hash, 'nested_reset_ns' => $reset, 'sql_ops' => $ops] + ($scope === 'setup' ? ['unused_db_cases' => $unused] : []);
}

/**
 * Two declarations can share a site, such as paths cut at the same length: they add up.
 * @param array<string, array<string, mixed>> $hooks
 * @param array<string, mixed> $hook
 */
function addHook(array &$hooks, array $hook): void
{
    $key = "{$hook['scope']} {$hook['site']}";
    if (isset($hooks[$key])) {
        foreach (['exposed_ns', 'phase_ns', 'nested_sleep_ns', 'nested_hash_ns', 'nested_reset_ns', 'sql_ops'] as $field) {
            $hook[$field] += $hooks[$key][$field];
        }
        if (isset($hook['unused_db_cases'])) {
            $hook['unused_db_cases'] = max($hook['unused_db_cases'], $hooks[$key]['unused_db_cases']);
        }
    }
    $hooks[$key] = $hook;
}

/**
 * Setup hooks only time while setup runs, and no hook runs more statements than the case.
 * @param array<string, mixed> $m
 * @param array<string, array<string, mixed>> $hooks
 * @return list<array<string, mixed>>
 */
function lifecycleHooks(array $m, array $hooks): array
{
    if (clipped($m, CLIP_HOOKS)) {
        return [];
    }
    $setup = array_filter($hooks, static fn(array $h): bool => $h['scope'] === 'setup');
    if (array_sum(array_column($setup, 'exposed_ns')) > $m['setup_ns'] || array_sum(array_column($hooks, 'sql_ops')) > $m['sql_ops']) {
        throw new \RuntimeException('Unbalanced lifecycle hooks');
    }
    return array_values($hooks);
}

/**
 * @param list<string> $fields Site, packages, nested sleep, then evidence specific to this boundary.
 * @return array<string, mixed>
 */
function boundaryLead(string $kind, int $calls, int $inclusive, int $wall, array $fields): array
{
    $site = array_shift($fields);
    $packages = array_shift($fields);
    $extras = ints($fields);
    $expected = ['redis' => 2, 'outbound_http' => 4][$kind] ?? 1;
    if (!$calls || $packages === null || count($extras) !== $expected) {
        throw new \RuntimeException('Malformed boundary evidence');
    }
    $sleep = array_shift($extras);
    if ($sleep > $inclusive) {
        throw new \RuntimeException('Unbalanced boundary sleep');
    }
    $lead = location((string) $site, $packages) + ['calls' => $calls, 'nested_sleep_ns' => $sleep];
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
function ranked(array $entries, string $by, int $limit = MAX_LISTED): array
{
    usort($entries, static fn(array $a, array $b): int => $b[$by] <=> $a[$by]);
    return array_slice($entries, 0, $limit);
}

/**
 * Records are complete lines, and each case ends with its own "." line. A
 * process that dies mid-write leaves at most one unterminated line and one
 * unfinished record; both are dropped, the completed cases are kept.
 * A case ended by exit() completes the process early, so it is not complete.
 * @param resource $fp The reader owns this stream and closes it on every exit.
 * @param-out bool $complete Whether the process reached its footer without stopping inside a case.
 * @param FixtureSeries|null $fixtures A series shared across processes; the caller finishes it.
 * @param DatasetSeries|null $datasets Likewise, for the rows of parametrized tests.
 * @return array<string, mixed> Totals, files and case lists, with findings still unranked.
 */
function readTrace($fp, ?bool &$complete = null, bool $allowEmpty = false, ?FixtureSeries $fixtures = null, ?DatasetSeries $datasets = null): array
{
    $files = $groups = $scans = $slowest = $excluded = $reasons = $leads = $hooks = $requestedGc = $drivers = [];
    $total = ['symfony_profiler_cases' => 0];
    $findings = new Findings();
    $aborted = false;
    $case = $context = $factory = $outside = $outsideHeader = null;
    $classes = [];
    $memory = new MemorySeries();
    $shared = $fixtures !== null;
    $sharedDatasets = $datasets !== null;
    $fixtures ??= new FixtureSeries();
    $datasets ??= new DatasetSeries();
    $done = false;
    $index = $invalid = 0;
    $cpuCoverage = true;
    $layerOf = eventLayers();
    // Every case of a file names it again: resolve each path once.
    $paths = [];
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
                        $aborted = $aborted || $reason === 'aborted';
                        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
                        if (++$invalid <= MAX_LISTED) {
                            $excluded[] = ['case_index' => $index, 'file' => relative($path), 'method' => $method, 'reason' => $reason];
                        }
                        continue 2;
                    }
                    break;
                case 'T':
                    if ($case === null && $n === 12 && preg_match('/^(?:[12]?\d|3[01])$/D', $row[1])) {
                        [$wall, $clipped, $sql, $duplicate, $peak, $setup, $http] = ints(array_slice($row, 0, 7));
                        [$file, $class, $method] = array_slice($row, 7, 3);
                        $sleepSite = location($row[10], $row[11]);
                        $case = compact('wall', 'clipped', 'sql', 'duplicate', 'peak', 'setup', 'http', 'file', 'class', 'method', 'sleepSite');
                        $groups = $scans = $leads = $classes = $hooks = $requestedGc = [];
                        $factory = null;
                        ++$index;
                        continue 2;
                    }
                    break;
                case 'X':
                    if ($case !== null && $context === null && $n === 13 && in_array($row[0], ['0', '1'], true)) {
                        [$pest, $factoryOps, $factoryPeak, $selectPeak, $factoryPdo] = ints(array_slice($row, 0, 5));
                        [$hashSite, $factoryHashSite] = [hashingScope($row, 5), hashingScope($row, 9)];
                        $context = compact('pest', 'factoryOps', 'factoryPeak', 'selectPeak', 'factoryPdo', 'hashSite', 'factoryHashSite');
                        continue 2;
                    }
                    break;
                case 'M':
                    if ($context !== null && ($n === 12 || $n === 10) && !isset($context['memoryStart']) && in_array($row[6], ['0', '1'], true)) {
                        [$memoryStart, $memoryEnd, $peakStart, $peakEnd, $collected, $maxSleep, $interleaved, $commands] = ints(array_slice($row, 0, 8));
                        $context += compact('memoryStart', 'memoryEnd', 'peakStart', 'peakEnd', 'collected', 'maxSleep', 'interleaved', 'commands');
                        $context['processSite'] = location($row[8], $row[9]);
                        // The two CPU fields are missing when the system could not read them.
                        $context['cpu'] = $n === 12 ? array_combine(CPU_METRICS, ints(array_slice($row, 10))) : [];
                        $cpuCoverage = $cpuCoverage && $n === 12;
                        continue 2;
                    }
                    break;
                case 'A':
                    if ($context !== null && $n === 6 && !isset($context['setupOps'])) {
                        [$setupOps, $setupFlushes, $setupBuilds, $setupLoads, $scenario, $setupSleep] = ints($row);
                        $context += compact('setupOps', 'setupFlushes', 'setupBuilds', 'setupLoads', 'scenario', 'setupSleep');
                        continue 2;
                    }
                    break;
                case 'D':
                    if ($context !== null && $n === 11 && !isset($context['maxOp'])) {
                        [$maxOp, $stalls, $stalled, $ddl, $truncates, $resetPdo, $resetBody] = ints(array_slice($row, 0, 7));
                        if (($maxOp >= STALL_NS) !== ($stalls > 0) || $stalled < $stalls * STALL_NS
                            || $stalled > $maxOp * $stalls || ($stalls && $stalled < $maxOp) || $resetBody > $resetPdo) {
                            throw new \RuntimeException('Inconsistent SQL stall timings');
                        }
                        [$stallSite, $resetSite] = [location($row[7], $row[8]), location($row[9], $row[10])];
                        $context += compact('maxOp', 'stalls', 'stalled', 'ddl', 'truncates', 'resetPdo', 'resetBody', 'stallSite', 'resetSite');
                        continue 2;
                    }
                    break;
                case 'R':
                    if ($case !== null && $context !== null && $n === 6 && in_array($row[0], ['request', 'body'], true)) {
                        $kind = $row[0] . '_reads';
                        [$peak, $ops, $pdo] = ints(array_slice($row, 1, 3));
                        if (isset($leads[$kind]) || $peak < REPEATED_READS || $peak > $case['peak']) {
                            throw new \RuntimeException('Invalid scoped reads');
                        }
                        $leads[$kind] = location($row[4], $row[5]) + ['peak_select_count' => $peak, 'sql_ops' => $ops, 'exposed_ns' => $pdo];
                        continue 2;
                    }
                    break;
                case 'L':
                    if ($context !== null && $n === 3 && !isset($leads['lazy_loading'])) {
                        [$lazy] = ints([$row[0]]);
                        $leads['lazy_loading'] = location($row[1], $row[2]) + ['exposed_ns' => $lazy];
                        continue 2;
                    }
                    break;
                case 'Q':
                    if ($context !== null && $n === 3) {
                        [$context['gcCalls'], $context['gcTime'], $context['gcCollected']] = ints($row);
                        continue 2;
                    }
                    if ($context !== null && $n === 4) {
                        [$calls, $time] = ints(array_slice($row, 0, 2));
                        $requestedGc[] = location($row[2], $row[3]) + ['calls' => $calls, 'exposed_ns' => $time];
                        continue 2;
                    }
                    break;
                case 'F':
                    if ($context !== null && $factory === null && $n === 6) {
                        [$top, $nested, $depth, $time, $cascade, $cascadeScan] = ints($row);
                        $factory = ['top_level' => $top, 'nested' => $nested, 'max_depth' => $depth,
                            'inclusive_ns' => $time, 'cascade_ns' => $cascade, 'cascade_scan_ns' => $cascadeScan];
                        continue 2;
                    }
                    break;
                case 'H':
                    if ($case !== null && $context !== null && $n === 9) {
                        addHook($hooks, lifecycleRow($row, $case['wall']));
                        continue 2;
                    }
                    break;
                case 'C':
                    if ($context !== null && $factory !== null && $factory['nested'] && $n === 6 && count($classes) < MAX_FACTORIES
                        && $row[0] !== '' && !isset($classes[$row[0]])) {
                        [$top, $nested, $time, $nestedTime, $cascadeTime] = ints(array_slice($row, 1));
                        if ($time > $factory['inclusive_ns'] || !$top && !$nested || $nestedTime > $time || ($nestedTime > 0 && !$nested)
                            || $cascadeTime > $time || ($cascadeTime > 0 && !$top)) {
                            throw new \RuntimeException('Invalid factory class measurements');
                        }
                        $classes[$row[0]] = ['top_level' => $top, 'nested' => $nested, 'calls' => $top + $nested, 'inclusive_ns' => $time,
                            'nested_ns' => $nestedTime, 'cascade_ns' => $cascadeTime];
                        continue 2;
                    }
                    break;
                case 'G':
                    if ($outsideHeader !== null && $n === 4 && isset($layerOf[$row[0]]) && !isset($groups[$row[0]])) {
                        [$calls, $exclusive, $inclusive] = ints(array_slice($row, 1));
                        $groups[$row[0]] = compact('calls', 'exclusive', 'inclusive');
                        continue 2;
                    }
                    if ($case !== null && $context !== null && $n >= 4 && !isset($groups[$row[0]])) {
                        $layer = $layerOf[$row[0]] ?? null;
                        if ($layer === null) {
                            break;
                        }
                        [$calls, $exclusive, $inclusive] = ints(array_slice($row, 1, 3));
                        if (in_array($row[0], BOUNDARIES[$layer] ?? [], true)) {
                            $leads[$layer] = boundaryLead($layer, $calls, $inclusive, $case['wall'], array_slice($row, 4));
                        } elseif ($row[0] === 'HttpWait' && $n === 7) {
                            $leads['http_wait'] = location($row[4], $row[5]) + ['stream_wait_ns' => ints([$row[6]])[0]];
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
                    if ($case === null && $outside === null && $outsideHeader === null && $n === 8) {
                        $outsideHeader = [...ints(array_slice($row, 0, 5)), $row[5], $row[6]];
                        $drivers = $row[7] === '' ? [] : explode(' ', $row[7]);
                        if (array_filter($drivers, static fn(string $d): bool => !preg_match(DRIVER_NAME, $d))) {
                            throw new \RuntimeException('Invalid database driver');
                        }
                        $groups = [];
                        continue 2;
                    }
                    break;
                case '.':
                    if ($outsideHeader !== null && $n === 0) {
                        /** @var array{int, int, int, int, int, string, string} $outsideHeader */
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
            // Count cases before --min-ms can discard a collector group from a shard.
            if (isset($groups['SymfonyProfiler'])) {
                ++$total['symfony_profiler_cases'];
            }
            if ($leads || $factory !== null) {
                diagnostics($m, $leads, $factory, $classes);
            }
            $context['hooks'] = lifecycleHooks($m, $hooks);
            $context['requestedGc'] = $requestedGc;
            $file = $paths[$case['file']] ??= relative($case['file']);
            $identity = ['file' => $file, 'method' => $case['method'], 'case_index' => $index];
            $slowest[] = $identity + ['wall_ns' => $case['wall']] + array_intersect_key($m, array_flip(CPU_METRICS));
            if (count($slowest) >= 2 * MAX_LISTED) {
                $slowest = ranked($slowest, 'wall_ns');
            }
            $files[$file] ??= [];
            add($files[$file], $m);
            $context['sleepSite'] = $case['sleepSite'];
            if (isset($context['maxOp']) || $m['layers_ns']['profiler']) {
                databaseLeads($m, $context, $leads);
            }
            suiteLeads($m, $scans, $leads);
            if (isset($context['setupOps'])) {
                $fixtures->observe($identity, $case['class'], $m, $context);
            }
            $memory->observe($identity, $m);
            $datasets->observe($identity, $m);
            caseFindings($findings, $identity, $m, $groups, $context, $leads);
            $case = $context = null;
        }
    } finally {
        fclose($fp);
    }
    $complete = $done && !$aborted;
    if (!$index) {
        if ($allowEmpty) {
            return [];
        }
        throw new \RuntimeException('No test cases observed. Check filters and runner startup.');
    }
    if (!$cpuCoverage) {
        $files = array_map(withoutCpu(...), $files);
    }
    // Sums and peaks regroup freely: fold the files once instead of every case twice.
    foreach ($files as $metrics) {
        add($total, $metrics);
    }
    // Even an entirely excluded selection must explain what happened.
    $total['invalid_tests'] = $invalid;
    if ($reasons) {
        ksort($reasons);
        $total['excluded_by_reason'] = $reasons;
    }
    $total += ['tests' => 0, 'wall_ns' => 0, 'layers_ns' => [], 'clipped_tests' => 0, 'db_without_pdo_tests' => 0];
    $memory->finish($findings);
    if (!$shared) {
        $fixtures->finish($findings);
    }
    if (!$sharedDatasets) {
        $datasets->finish($findings);
    }
    return ['totals' => $total, 'files' => $files, 'slowest' => ranked($slowest, 'wall_ns'), 'excluded' => $excluded,
        'findings' => $findings, 'database_drivers' => $drivers] + ($outside !== null ? ['outside' => $outside] : []);
}
