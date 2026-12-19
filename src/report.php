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
const CLIP_LIMITS = [CLIP_SQL => 'sql_templates', CLIP_SCANS => 'managed_scans', CLIP_FACTORIES => 'factory_classes',
    CLIP_HOOKS => 'lifecycle_hooks'];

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
] + BOUNDARIES;

/** Metrics aggregated with max() instead of a sum. */
const PEAK_METRICS = ['peak_template_count' => 1, 'factory_peak_template_count' => 1, 'factory_peak_select_count' => 1, 'max_depth' => 1,
    'max_sleep_ns' => 1, 'max_sql_op_ns' => 1, 'max_wait_ns' => 1, 'peak_mem_bytes' => 1, 'peak_increase_bytes' => 1];

/** Slowest and excluded cases listed in the report. */
const MAX_LISTED = 10;

/** A database driver as the extension names it: a PDO DSN scheme, or mysqli. */
const DRIVER_NAME = '/^[a-z0-9_]{1,16}$/D';

/** Findings shown by human(), in rank order. */
const HUMAN_FINDINGS = 6;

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
    $files = $groups = $scans = $slowest = $excluded = $reasons = $leads = $hooks = $drivers = [];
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
                    if ($case === null && $n === 12 && preg_match('/^(?:\d|1[0-5])$/D', $row[1])) {
                        [$wall, $clipped, $sql, $duplicate, $peak, $setup, $http] = ints(array_slice($row, 0, 7));
                        [$file, $class, $method] = array_slice($row, 7, 3);
                        $sleepSite = location($row[10], $row[11]);
                        $case = compact('wall', 'clipped', 'sql', 'duplicate', 'peak', 'setup', 'http', 'file', 'class', 'method', 'sleepSite');
                        $groups = $scans = $leads = $classes = $hooks = [];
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
                    if ($context !== null && $n === 10 && !isset($context['memoryStart']) && in_array($row[6], ['0', '1'], true)) {
                        [$memoryStart, $memoryEnd, $peakStart, $peakEnd, $collected, $maxSleep, $interleaved, $commands] = ints(array_slice($row, 0, 8));
                        $context += compact('memoryStart', 'memoryEnd', 'peakStart', 'peakEnd', 'collected', 'maxSleep', 'interleaved', 'commands');
                        $context['processSite'] = location($row[8], $row[9]);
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
            $file = $paths[$case['file']] ??= relative($case['file']);
            $identity = ['file' => $file, 'method' => $case['method'], 'case_index' => $index];
            $slowest[] = $identity + ['wall_ns' => $case['wall']];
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

/** Which limits clipped, and what that leaves out, since each table feeds its own findings.
 * @param array<string, mixed> $totals
 */
function humanClipped(array $totals): void
{
    $excluded = ['sql_templates' => ['scoped and factory repeated reads', 'over 4,096 distinct SQL statements'],
        'managed_scans' => ['managed-set growth and heavy identity maps', 'over 32,768 Doctrine scans or 262,144 object handles'],
        'factory_classes' => ['factory cascades', 'over 64 factory classes or a class name over 255 bytes'],
        'lifecycle_hooks' => ['shared lifecycle hooks', 'over 64 setUp or tearDown hooks']];
    $limits = [];
    foreach ($totals['clipped_limits'] ?? [] as $limit => $cases) {
        [$findings, $table] = $excluded[$limit] ?? ['some findings', $limit];
        $limits[] = sprintf('%s (%s, %d case(s))', $findings, $table, $cases);
    }
    printf("WARNING: counters clipped for %d case(s)%s.\n", $totals['clipped_tests'], $limits ? '; left out there: ' . implode('; ', $limits) : '');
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
    if ($doc['database_drivers'] ?? []) {
        printf("Database drivers: %s\n", implode(', ', $doc['database_drivers']));
    }
    if ($doc['partial']) {
        printf("WARNING: partial report; %d test process(es) stopped before finishing. Only cases completed before then are included.\n",
            $doc['incomplete_processes']);
    }
    if ($a['invalid_tests']) {
        printf("WARNING: %d invalid case(s) excluded.\n", $a['invalid_tests']);
        foreach ($doc['excluded'] as $x) {
            $reason = match ($x['reason']) {
                'process_isolation' => 'separate process; add --process-isolation after the runner to profile it',
                'fiber' => 'fibers Dawdle cannot follow: over 16 at once, or one suspended inside a factory build or flush scan',
                'depth' => 'more than 2048 nested observed calls',
                'aborted' => 'exit() or a fatal error ended the process inside this case',
                default => 'unbalanced call stack',
            };
            printf("  #%d %s::%s (%s)\n", $x['case_index'], $x['file'], $x['method'], $reason);
        }
        if ($a['invalid_tests'] > count($doc['excluded'])) {
            $reasons = [];
            foreach ($a['excluded_by_reason'] ?? [] as $reason => $n) {
                $reasons[] = "$n $reason";
            }
            printf("  +%d more excluded case(s)%s.\n", $a['invalid_tests'] - count($doc['excluded']),
                $reasons ? '; all excluded by reason: ' . implode(', ', $reasons) : '');
        }
        if (!$a['tests']) {
            return;
        }
    }
    if ($a['db_without_pdo_tests']) {
        printf("WARNING: database activity without PDO or mysqli statements in %d case(s); queries through other drivers are not counted.\n",
            $a['db_without_pdo_tests']);
    }
    foreach (array_slice($layers, 0, 5, true) as $k => $v) {
        printf("  %-18s %8.3f s %5.1f%%\n", $k, $v / 1e9, 100 * $v / max(1, $time));
    }
    if ($a['clipped_tests']) {
        humanClipped($a);
    }
    if (isset($doc['outside'])) {
        humanOutside($doc['outside'], $time, isset($doc['workers']));
    }

    echo "Slowest tests:\n";
    foreach (array_slice($doc['slowest'], 0, 3) as $x) {
        printf("  %8.3f s  %s::%s (#%d)\n", $x['wall_ns'] / 1e9, $x['file'], $x['method'], $x['case_index']);
    }
    humanFindings($doc);
}

/** The heaviest findings, plus the heaviest N+1 candidate: repeated reads matter even when they are fast.
 * @param array<string, mixed> $doc A report or a merged report.
 */
function humanFindings(array $doc): void
{
    /** @var list<array<string, mixed>> $findings */
    $findings = $doc['findings'];
    $minMs = (float) $doc['min_ms'];
    $time = (int) $doc['totals']['wall_ns'];
    if (!$findings) {
        printf("No finding above %s ms across the suite.\n", rtrim(rtrim(number_format($minMs, 3, '.', ''), '0'), '.') ?: '0');
        return;
    }
    $shown = array_slice($findings, 0, HUMAN_FINDINGS);
    foreach (array_slice($findings, HUMAN_FINDINGS) as $f) {
        if ($f['kind'] === 'repeated_reads' && $f['peak_select_count'] >= REPEATED_READ_COUNT) {
            $shown[] = $f;
            break;
        }
    }
    echo "Investigate (time at stake across the suite; findings overlap, not savings):\n";
    $located = array_values(array_filter($findings, static fn(array $f): bool => !isset($f['top_files'])));
    $explained = explained($located, $doc['totals']['layers_ns'], $doc['files']);
    foreach ($shown as $f) {
        $label = $f['kind'] . (isset($f['layer']) ? " {$f['layer']}" : '') . (isset($f['pattern']) ? " ({$f['pattern']})" : '')
            . (isset($f['scope']) ? " ({$f['scope']})" : '');
        $spread = isset($f['cases']) ? sprintf('%d %s', $f['cases'], $f['cases'] === 1 ? 'case' : 'cases') : '';
        $spread .= ($spread !== '' ? ' in ' : '') . sprintf('%d %s', $f['files'], $f['files'] === 1 ? 'file' : 'files');
        // Findings rank by the time other findings do not already cover: show it when it explains the order.
        $net = max(0, weight($f, $explained));
        $spread .= $net <= 0.8 * $f['exposed_ns'] ? sprintf(' (%.3f s net of other findings)', $net / 1e9) : '';
        printf("  %-26s %9.3f s %5.1f%%  %s\n", reportLabel($label), $f['exposed_ns'] / 1e9, 100 * $f['exposed_ns'] / max(1, $time), $spread);
        printf("    %s\n    %s\n", reportLabel(findingPlace($f)), reportLabel($f['advice']));
    }
    if (count($findings) > count($shown)) {
        printf("  +%d more finding(s) in the JSON report.\n", count($findings) - count($shown));
    }
}

/** Reports can come from other checkouts. Don't replay terminal control codes. */
function reportLabel(string $value): string
{
    return (string) preg_replace('/\p{Cc}/u', '?', $value);
}

/** Where to look: the call site and packages, the file, or the first example.
 * @param array<string, mixed> $f
 */
function findingPlace(array $f): string
{
    if (isset($f['top_files'])) {
        $top = $f['top_files'][0];
        return sprintf('top file %s (%.3f s across its %d case(s))', $top['file'], $top['layer_ns'] / 1e9, $top['tests']);
    }
    $packages = $f['packages'] ?? [];
    $via = count($packages) > 1 ? ' (via ' . end($packages) . ')' : '';
    $place = match (true) {
        isset($f['site']) && $packages !== [] => "at {$f['site']} in {$packages[0]}$via",
        isset($f['site']) => "at {$f['site']}",
        $packages !== [] => "in {$packages[0]}$via",
        isset($f['factory']) => "factory {$f['factory']}",
        isset($f['file']) => "in {$f['file']}",
        default => '',
    };
    $x = $f['examples'][0];
    return ($place !== '' ? "$place; " : '') . "e.g. {$x['file']}::{$x['method']} (#{$x['case_index']})"
        . (isset($x['site']) ? " at {$x['site']}" : '')
        . match ($f['kind']) {
            'repeated_reads' => isset($x['peak_select_count'])
                ? ": {$x['peak_select_count']} identical SELECTs in this example (peak: {$f['peak_select_count']})" : '',
            'memory_retention' => '. File mem_retained_bytes sums net changes across cases and can exceed peak_mem_bytes.',
            default => '',
        };
}
