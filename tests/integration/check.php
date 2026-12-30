<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/findings.php';

/**
 * Validates one Dawdle JSON report against what its integration test must produce.
 *
 * Usage: php check.php <name> <json-path>   e.g. php check.php ObservationTest out.json
 */

/** Kinds that only restated a layer: Level 1 measures them, Level 2 never reports them. */
const LAYER_ONLY = ['kernel', 'eloquent', 'faker', 'mockery', 'prophecy', 'cake_orm', 'cake_fixtures', 'fixtures', 'factory',
    'laravel_boot', 'database_reset', 'gc', 'repeated_sql', 'hashing', 'factory_hash', 'wait_or_spawn', 'redis', 'crypto_kdf',
    'mailer', 'blade', 'bus', 'filesystem_scan'];

function ensure(bool $ok, string $why): void
{
    if (!$ok) {
        throw new RuntimeException($why);
    }
}

function calls(array $totals, string $event): int
{
    return $totals['events'][$event]['calls'] ?? 0;
}

/** Findings of a kind, or hotspots on one layer, in rank order. */
function found(array $report, string $kind, ?string $layer = null): array
{
    return array_values(array_filter($report['findings'], static fn(array $f): bool => $f['kind'] === $kind
        && ($layer === null || ($f['layer'] ?? null) === $layer)));
}

/** The example cases of these findings by method; each case contributes once. */
function examples(array $findings): array
{
    $byMethod = [];
    foreach ($findings as $f) {
        foreach ($f['examples'] as $x) {
            ensure(!isset($byMethod[$x['method']]), "{$x['method']}: one case in two findings of a kind");
            $byMethod[$x['method']] = $x + ['finding' => $f];
        }
    }
    return $byMethod;
}

/** The site is a line of the test file, or of a shared helper, never vendor code. */
function siteOf(array $f, string $name): bool
{
    return preg_match("~/(?:$name|Support/\\w+)\\.php:[1-9]\\d*$~", $f['site'] ?? '') === 1 && !str_contains($f['site'], '/vendor/');
}

/** Checks shared by every report: contract, accounting and privacy. */
function validate(string $name, string $raw, int $tests): array
{
    $r = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    ensure(($r['schema'] ?? null) === 'dawdle/2', "$name: schema must be dawdle/2");
    ensure(!isset($r['signals']) && is_array($r['findings']) && array_is_list($r['findings']) && array_is_list($r['frameworks']),
        "$name: findings and frameworks must be lists");
    ensure(array_key_exists('min_ms', $r) && is_numeric($r['min_ms']), "$name: min_ms is missing");
    ensure(($r['runner_exit'] ?? null) === 0 && $r['partial'] === false, "$name: runner exit status");
    // A reader that stops early still gets the outcome, the totals, what they leave out and the findings, line by line.
    $keys = array_keys($r);
    $summary = [...(isset($r['outside']) ? ['outside'] : []), 'excluded', 'findings'];
    ensure(array_slice($keys, 0, 4) === ['schema', 'php', 'runner_exit', 'runner_ns'] && end($keys) === 'files'
        && array_slice($keys, array_search('totals', $keys, true) + 1, count($summary)) === $summary
        && substr_count($raw, "\n") > 100, "$name: report order and layout");
    ensure(!str_contains($raw, 'canary') && !str_contains($raw, 'eval()'), "$name: sensitive or generated data in the report");

    // Advice names APIs such as Http::fake(), so only URLs count as transport metadata.
    ensure(!preg_match('~https?://|tcp://|127\.0\.0\.1|@example\.test~i', $raw), "$name: transport metadata in report");

    $t = $r['totals'];
    ensure($t['tests'] === $tests, "$name: expected $tests cases, got {$t['tests']}");
    ensure($t['invalid_tests'] === (in_array($name, ['RecoveryTest', 'IsolationTest', 'DepthTest'], true) ? 1 : 0), "$name: invalid cases");
    ensure($t['clipped_tests'] === (in_array($name, ['SqlFloodTest', 'HookTable', 'RuntimeTest'], true) ? 1 : 0), "$name: clipped cases");
    ensure(array_sum(array_column($r['files'], 'tests')) === $t['tests'], "$name: file inventory");
    foreach (['cpu_ns', 'child_cpu_ns'] as $cpu) {
        ensure(array_sum(array_column($r['files'], $cpu)) === $t[$cpu], "$name: $cpu of the files does not add up");
    }
    foreach ([$t, ...array_values($r['files'])] as $v) {
        ensure(array_sum($v['layers_ns']) === $v['wall_ns'], "$name: layers do not add up to wall time");
        ensure(
            $v['factory_peak_select_count'] <= $v['factory_peak_template_count']
            && $v['factory_peak_template_count'] <= $v['peak_template_count']
            && $v['factory_sql_ops'] <= $v['sql_ops'],
            "$name: factory scope exceeds total scope",
        );
    }
    // Findings rank by the time each adds to the others: hotspots by what no finding explains.
    $explained = Dawdle\explained(array_values(array_filter($r['findings'], static fn(array $f): bool => !isset($f['top_files']))),
        $r['totals']['layers_ns'], $r['files']);
    $previous = PHP_INT_MAX;
    foreach ($r['findings'] as $f) {
        ensure(!in_array($f['kind'], LAYER_ONLY, true), "$name: layer-only finding {$f['kind']}");
        $weight = Dawdle\weight($f, $explained);
        ensure($f['exposed_ns'] > 0 && $weight >= 0 && $weight <= $previous, "$name: findings ranked by the time they add");
        $previous = $weight;
        ensure(is_string($f['advice']) && $f['advice'] !== '' && is_string($f['framework']), "$name: {$f['kind']} advice");
        foreach ($f['packages'] ?? [] as $package) {
            ensure(preg_match('~^[a-z0-9_.-]+/[a-z0-9_.-]+$~', $package) === 1, "$name: package $package");
        }
        if (isset($f['top_files'])) {
            ensure($f['kind'] === 'hotspot' && str_starts_with($f['advice'], 'No specific cause found.')
                && !isset($f['cases'], $f['examples']), "$name: layer hotspot shape");
            continue;
        }
        ensure($f['cases'] >= count($f['examples']) && count($f['examples']) >= 1 && count($f['examples']) <= 3
            && array_sum(array_column($f['examples'], 'exposed_ns')) <= $f['exposed_ns'], "$name: {$f['kind']} examples");
        ensure(!str_contains($f['site'] ?? '', '/vendor/'), "$name: {$f['kind']} site in vendor code");
    }

    return $r;
}

function exact(array $t, array $events, string $name): void
{
    foreach ($events as $event => $n) {
        ensure(calls($t, $event) === $n, "$name: event $event expected $n, got " . calls($t, $event));
    }
}

function positive(array $t, array $events, string $name): void
{
    foreach ($events as $event) {
        ensure(calls($t, $event) > 0, "$name: event $event not observed");
    }
}

/** The site of the line that carries "// site: $marker" in an integration test. */
function markedSite(string $name, string $marker): string
{
    $lines = preg_grep("~// site: $marker$~", file(__DIR__ . "/$name.php", FILE_IGNORE_NEW_LINES) ?: []);
    ensure(count($lines) === 1, "$name: one line marked $marker");
    return "../../integration/$name.php:" . (array_key_first($lines) + 1);
}

function checkReads(array $report, string $scope, string $event, array $methods, string $name, string $recipe): void
{
    $t = $report['totals'];
    exact($t, [$event => 6 * count($methods)], $name);
    $findings = found($report, 'repeated_reads');
    ensure(array_unique(array_column($findings, 'scope')) === [$scope], "$name: reads leaked to another scope");
    $lazy = found($report, 'lazy_loading');
    foreach ([$findings, $lazy] as $leads) {
        ensure(array_sum(array_column($leads, 'cases')) === count($methods), "$name: wrong number of leads");
        // Close exposures can swap places on a loaded host: compare the set.
        $got = array_keys(examples($leads));
        sort($got);
        $want = $methods;
        sort($want);
        ensure($got === $want, "$name: wrong methods");
        foreach ($leads as $f) {
            ensure($f['exposed_ns'] > 0 && siteOf($f, $name) && str_contains($f['advice'], $recipe), "$name: time, site or recipe");
        }
    }
    foreach (examples($findings) as $x) {
        ensure($x['finding']['peak_select_count'] === 6 && $x['peak_select_count'] === 6 && $x['sql_ops'] === 7, "$name: scoped counts");
    }
    foreach (examples($lazy) as $x) {
        ensure($x['calls'] === 6, "$name: lazy calls");
    }
    ensure(array_sum(array_column($lazy, 'exposed_ns')) === $t['events'][$event]['inclusive_ns'], "$name: inclusive time");
}

function checkCascades(array $report, string $namespace, int $top, int $nested, array $expected, string $recipe): void
{
    $profile = $report['totals']['factory_profile'];
    ensure($profile === current($report['files'])['factory_profile'], "$namespace: per-file profile");
    ensure($profile['top_level'] === $top && $profile['nested'] === $nested && $profile['calls'] === $top + $nested
        && $profile['max_depth'] === 3, "$namespace: profile counts, delegation or batch overhead");
    $leads = found($report, 'factory_cascade');
    ensure(array_sum(array_column($leads, 'cases')) === count($expected), "$namespace: wrong number of cascades");
    ensure($profile['inclusive_ns'] > $profile['cascade_ns'] && $profile['cascade_ns'] === array_sum(array_column($leads, 'exposed_ns')),
        "$namespace: cascade exposure must not include flat builds");
    ensure($profile['cascade_scan_ns'] === 0 && !array_sum(array_column($leads, 'nested_scan_ns')), "$namespace: no flush inside the builds");
    $byMethod = examples($leads);
    foreach ($expected as $method => [$roots, $children, $depth]) {
        $s = $byMethod[$method];
        ensure($s['top_level'] === $roots && $s['nested'] === $children && $s['max_depth'] === $depth
            && $s['calls'] === $roots + $children && $s['exposed_ns'] > 0, "$method: logical builds");
        $factory = "Dawdle\\Tests\\$namespace\\";
        $rootClass = $factory . ($depth === 3 ? 'StreetFactory' : 'CityFactory');
        ensure($s['finding']['factory'] === $rootClass && str_contains($s['finding']['advice'], $recipe), "$method: grouped by root factory");
        $root = $s['by_class'][$rootClass];
        $leaf = $s['by_class'][$factory . 'CountryFactory'];
        ensure($root['inclusive_ns'] === $s['exposed_ns'] && $root['nested'] === 0 && $leaf['inclusive_ns'] > 0
            && $leaf['nested'] === ($depth === 3 ? intdiv($children, 2) : $children), "$method: per-class timing and nesting");
    }
}

/** One factory loop, of one case, located at its test file and measured by the case's flat builds. */
function checkFactoryLoop(array $report, string $name, int $top, int $nested, string $method, string $framework, string $recipe): void
{
    $profile = $report['totals']['factory_profile'];
    ensure($profile['top_level'] === $top && $profile['nested'] === $nested, "$name: factory profile counts");
    $loops = found($report, 'factory_loop');
    $x = $loops[0]['examples'][0] ?? [];
    ensure(count($loops) === 1 && $loops[0]['cases'] === 1 && $x['method'] === $method && $loops[0]['file'] === $x['file']
        && str_ends_with($x['file'], "$name.php") && $loops[0]['calls'] === 25 && $loops[0]['max_builds'] === 25,
        "$name: one loop of 25 builds at its file");
    ensure($x['exposed_ns'] > 0 && $x['exposed_ns'] < $profile['inclusive_ns'] && $loops[0]['framework'] === $framework
        && str_contains($loops[0]['advice'], $recipe), "$name: flat build time and recipe");
}

/**
 * Boundary calls are located by their caller: outbound HTTP has a diagnosis of
 * its own, the others are hotspots on their layer. Every unlisted case is a
 * negative control. Multi-cURL can take several ticks.
 */
function checkBoundary(array $report, string $layer, string $event, array $expected, string $name): void
{
    $t = $report['totals'];
    $leads = $layer === 'outbound_http' ? found($report, 'outbound_http') : found($report, 'hotspot', $layer);
    ensure(array_sum(array_column($leads, 'cases')) === count($expected) && $t['layers_ns'][$layer] > 0, "$layer: missing or unexpected finding");
    foreach ($leads as $f) {
        // A call made entirely from vendor code, like Testbench booting, is located by its packages.
        ensure(isset($f['site']) ? siteOf($f, $name) : isset($f['packages']), "$layer: site");
        ensure($f['calls'] > 0 && $f['exposed_ns'] > 0, "$layer: calls and exposure");
    }
    foreach (examples($leads) as $method => $x) {
        ensure(array_key_exists($method, $expected) && $x['calls'] > 0
            && ($expected[$method] === null || $x['calls'] === $expected[$method]), "$method: $layer calls");
    }
    exact($t, [$event => array_sum(array_column($leads, 'calls'))], $layer);
    if ($layer !== 'outbound_http') {
        ensure(array_sum(array_column($leads, 'exposed_ns')) === $t['events'][$event]['inclusive_ns'], "$layer: inclusive time");
    }
}

/** @param list<string> $reloaded What loads from files again after the first boot: config, routes or both. */
function checkLaravelBoot(string $raw, string $name, array $reloaded): void
{
    $r = validate($name, $raw, 20);
    $t = $r['totals'];
    exact($t, ['AppBootstrap' => 20, 'Request' => 20, 'ConfigReload' => in_array('config', $reloaded, true) ? 19 : 0,
        'RouteReload' => in_array('routes', $reloaded, true) ? 19 : 0], $name);
    $scans = found($r, 'hotspot', 'filesystem_scan');
    ensure(count($scans) === 1 && $scans[0]['site'] === markedSite('Support/LaravelApp', 'provider scan') && $scans[0]['cases'] === 20
        && $scans[0]['calls'] === 20 && calls($t, 'FilesystemScan') === 20
        && $scans[0]['exposed_ns'] === $t['events']['FilesystemScan']['inclusive_ns'], "$name: only the provider's scan");
    $advice = found($r, 'hotspot', 'laravel_app')[0]['advice'] ?? '';
    foreach (['config' => 'WithCachedConfig', 'routes' => 'WithCachedRoutes'] as $what => $trait) {
        ensure(str_contains($advice, $trait) === in_array($what, $reloaded, true), "$name: $trait recipe");
    }
    ensure(str_contains($advice, 'service providers'), "$name: boot recipe");
}

function checkStall(array $r, string $name): void
{
    $t = $r['totals'];
    $stalls = found($r, 'slow_sql');
    ensure(count($stalls) === 1 && array_keys(examples($stalls)) === ['testBlockedWriteTimesOut'],
        "$name: lock and fast control, got " . json_encode(array_map(static fn(array $f): array => [$f['site'] ?? '', $f['cases'],
            array_keys(examples([$f])), $f['max_sql_op_ns']], $stalls)));
    $stall = $stalls[0];
    ensure($t['max_sql_op_ns'] >= 250_000_000 && $stall['max_sql_op_ns'] === $t['max_sql_op_ns']
        && $stall['exposed_ns'] === $stall['max_sql_op_ns'] && $stall['stalled_ops'] === 1, "$name: individual SQL timing");
    ensure(siteOf($stall, $name) && str_contains($stall['advice'], 'EXPLAIN'), "$name: lock site");
    ensure($t['layers_ns']['profiler'] === array_sum(array_column(found($r, 'profiler_in_test'), 'exposed_ns')), "$name: exclusive collection");
}

$checks = [
    'PrepareTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $t = $r['totals'];
        exact($t, ['Prepare' => 2, 'Execute' => 1], $name);
        ensure($t['sql_ops'] === 1, 'preparation is not execution');
        $stalls = found($r, 'slow_sql');
        ensure(count($stalls) === 1 && array_keys(examples($stalls)) === ['testBlockedPrepareTimesOut'], 'blocked prepare only');
        $stall = $stalls[0];
        ensure($stall['examples'][0]['total_sql_ops'] === 1 && $stall['stalled_ops'] === 1 && siteOf($stall, $name), 'prepare stall');
        ensure($stall['exposed_ns'] === $t['max_sql_op_ns'] && $t['max_sql_op_ns'] >= 250_000_000, 'prepare timing');
    },

    'DoctrineDiagnosticsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 14);
        ensure($r['frameworks'] === ['symfony', 'doctrine'], 'frameworks from hooked events');
        checkStall($r, $name);
        $ddl = examples(found($r, 'destructive_db_reset'));
        $blocked = $ddl['testRepeatedReadsBesideBlockedDdl'] ?? [];
        ensure(($blocked['exposed_ns'] ?? 0) >= 250_000_000 && $blocked['ddl_ops'] === 1 && $blocked['finding']['scope'] === 'body'
            && str_contains($blocked['finding']['advice'], 'The test body changes the schema'), 'slow DDL is schema work, not a stall');
        ensure(count($ddl) === 4 && $ddl['testManualDdl']['ddl_ops'] === 5 && empty($ddl['testManualDdl']['finding']['has_subprocesses']),
            'direct and prepared DDL only');
        ensure(siteOf($ddl['testManualDdl']['finding'], $name) && $ddl['testManualDdl']['finding']['packages'] === ['doctrine/dbal'], 'DDL site');
        $truncate = $ddl['testManualTruncateAttempt'];
        ensure($truncate['truncate_ops'] === 1 && !$truncate['ddl_ops'] && siteOf($truncate['finding'], $name), 'TRUNCATE attempt');
        $reads = examples(found($r, 'repeated_reads'));
        ksort($reads);
        ensure(array_keys($reads) === ['testIndentedStatements', 'testRepeatedReadsBesideBlockedDdl']
            && $reads['testIndentedStatements']['sql_ops'] === 5, 'indented reads and savepoints');
        ensure($reads['testRepeatedReadsBesideBlockedDdl']['exposed_ns'] < 250_000_000, 'repeated reads time only their own statements');
        $child = $ddl['testManualDdlWithChild']['finding'];
        ensure($child['has_subprocesses'] && $child['scope'] === 'body' && !str_contains($child['advice'], 'dama'),
            'no blind rollback with a child');
        $debug = array_combine(array_map(static fn(array $f): string => implode(',', $f['collectors']), found($r, 'profiler_in_test')),
            found($r, 'profiler_in_test'));
        ensure(count($debug) === 3 && $debug['SymfonyProfiler']['examples'][0]['method'] === 'testProfilerEnabledCollects'
            && str_contains($debug['SymfonyProfiler']['advice'], 'enableProfiler()')
            && !str_contains($debug['SymfonyProfiler']['advice'], 'collect: false'), 'enabled Symfony profiler only');
        ensure($debug['DoctrineDebug']['examples'][0]['method'] === 'testDebugMiddlewareCollectsQueries', 'Symfony Doctrine debug middleware');
        // Query-budget tests read the db collector: turning DBAL profiling off would empty it without failing them.
        ensure(preg_match("~getCollector\\('db'\\).*profiling off~s", $debug['DoctrineDebug']['advice']) === 1, 'check the db collector first');
        $logging = $debug['DoctrineLogger'];
        ensure($logging['examples'][0]['method'] === 'testLoggingMiddlewareWrapsConnection' && $logging['calls'] === 2, 'Doctrine logging middleware');
    },

    'LaravelDiagnosticsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        checkStall($r, $name);
        exact($r['totals'], ['QueryEvent' => 4], $name);
        $ddl = found($r, 'destructive_db_reset');
        ensure(count($ddl) === 1 && $ddl[0]['cases'] === 2 && array_column($ddl[0]['examples'], 'ddl_ops') === [3, 3]
            && $ddl[0]['framework'] === 'laravel' && $ddl[0]['scope'] === 'body'
            && $ddl[0]['site'] === markedSite($name, 'ddl'), 'Laravel direct and prepared DDL');
        $debug = found($r, 'profiler_in_test');
        $log = examples($debug);
        ensure(count($debug) === 1 && $debug[0]['collectors'] === ['LaravelQueryLog'] && $debug[0]['cases'] === 2 && $debug[0]['calls'] === 4
            && $log['testQueryLogEnabledRecordsManualDdl']['calls'] === 3 && isset($log['testControlWithoutDdl']), 'query log on/off');
    },

    'RetentionTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 10);
        $entries = found($r, 'memory_retention');
        ensure(count($entries) === 1 && $entries[0]['examples'][0]['retained_over'] === 'file' && $entries[0]['cases'] === 9
            && $entries[0]['examples'][0]['retained_bytes'] >= (16 << 20) && str_ends_with($entries[0]['file'], "$name.php"),
            'sub-threshold allocations accumulate across cases');
        // Weighed by the collector's time in the eligible cases, not by their wall time.
        $gc = $r['files'][$entries[0]['file']]['layers_ns']['gc'];
        ensure($entries[0]['exposed_ns'] > 0 && $entries[0]['exposed_ns'] <= $gc, 'retention weighs its GC time');
    },

    'RuntimeTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 11);
        $t = $r['totals'];
        ensure($t['gc_collected'] >= 200 && $t['gc_calls'] >= 6, 'GC collection counts');
        // Who asks for a collection: a line of the application, or a library whatever line calls it. PHP's own are nobody's.
        $asked = examples(array_filter(found($r, 'explicit_gc'), static fn(array $f): bool => $f['examples'][0]['method'] !== 'testManyCallersCollect'));
        ksort($asked);
        ensure($t['explicit_gc_calls'] === 1 + 13 + 10 + 2032 && $t['clipped_limits'] === ['gc_callers' => 1], 'every requested collection counts');
        ensure(array_map(static fn(array $x): int => $x['calls'], $asked) === ['testCollectedCycles' => 1, 'testLibraryCollects' => 13, 'testLowYield' => 10]
            && $t['gc_calls'] > $t['explicit_gc_calls'], 'requested collections only');
        ensure($asked['testLowYield']['finding']['site'] === markedSite($name, 'collect') && !isset($asked['testLowYield']['finding']['packages']),
            'the line that asks');
        $library = $asked['testLibraryCollects'];
        ensure($library['finding']['packages'] === ['acme/sleeper'] && !isset($library['finding']['site'])
            && in_array($library['site'], [markedSite($name, 'library collects'), markedSite($name, 'library collects last')], true), 'the library that asks');
        ensure(array_sum(array_column(found($r, 'explicit_gc'), 'exposed_ns')) < $t['layers_ns']['gc'], 'requested time is part of the layer');
        $thrashing = examples(found($r, 'gc_thrashing'));
        $thrashed = $thrashing ? array_sum(array_column($thrashing, 'exposed_ns')) : 0;
        ensure(!array_intersect_key($thrashing, ['testLowYield' => 1, 'testLibraryCollects' => 1, 'testManyCallersCollect' => 1])
            && $thrashed + $t['explicit_gc_ns'] <= $t['layers_ns']['gc'], 'requested collections are never frequent ones too');
        // The next case releases the block one case retained: the file keeps nothing.
        ensure(!found($r, 'memory_retention') && $t['mem_retained_bytes'] < (4 << 20) && $t['peak_mem_bytes'] > (5 << 20),
            'a later release cancels retention');
        $sleep = examples(found($r, 'sleep'));
        ensure($sleep['testFixedDelay']['finding']['pattern'] === 'fixed' && $sleep['testFixedDelay']['max_sleep_ns'] > 0, 'fixed delay');
        ensure($sleep['testPollDatabase']['finding']['pattern'] === 'polling' && $sleep['testPollDatabase']['calls'] === 2, 'SQL polling');
        $reads = examples(found($r, 'repeated_reads'))['testPollDatabase']['finding'];
        ensure($reads['polling_cases'] === 1 && str_contains($reads['advice'], 'state change'), 'repeated polling reads');
        ensure($sleep['testWaitForProcess']['finding']['pattern'] === 'polling' && $sleep['testWaitForProcess']['spawns_in_case'] === 1, 'child wait');
        // Polling children lasts as long as they run: the recipe is about the children, not the interval or a clock.
        $children = $sleep['testPollChildren'];
        ensure($children['spawns_in_case'] === 3 && $children['calls'] >= 3 && $children['finding']['pattern'] === 'polling'
            && str_contains($children['finding']['advice'], 'up to 3 child processes') && !str_contains($children['finding']['advice'], 'interval')
            && !str_contains($children['finding']['advice'], 'clock'), 'polling children');
        $process = examples(found($r, 'hotspot', 'process'));
        ksort($process);
        ensure(array_keys($process) === ['testPollChildren', 'testWaitForProcess'] && siteOf($process['testPollChildren']['finding'], $name)
            && $process['testPollChildren']['spawns'] === 3, 'spawn sites');
    },

    'InfrastructureTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        checkBoundary($r, 'crypto_kdf', 'CryptoKdf', ['testKeyGenerationAndDerivation' => 3], $name);
        checkBoundary($r, 'filesystem_scan', 'FilesystemScan', ['testScans' => 3, 'testFinder' => 1], $name);
        $hash = examples(found($r, 'password_hashing'));
        ksort($hash);
        ensure(array_keys($hash) === ['testPasswordHashDefaultCost', 'testPasswordHashIsSeparate', 'testPasswordHashStringCost'],
            'KDF leaked into hashing');
        // Direct calls are fixed at their own lines, each with the cost PHP used: this PHP's default without options.
        $costs = array_map(static fn(array $x): ?int => siteOf($x['finding'], $name) ? $x['finding']['max_cost'] ?? null : null, $hash);
        ensure($costs === ['testPasswordHashDefaultCost' => PHP_VERSION_ID >= 80400 ? 12 : 10, 'testPasswordHashIsSeparate' => 4,
            'testPasswordHashStringCost' => 5], "$name: direct hashing sites and costs");
    },

    'TransportTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 16);
        // A stream has no request that Dawdle saw: its wait is a finding of its own, at the line that waited.
        $stream = array_filter($r['findings'], static fn(array $f): bool => $f['kind'] === 'outbound_http' && !isset($f['calls']));
        ensure(count($stream) === 1 && reset($stream)['site'] === markedSite($name, 'stream wait')
            && reset($stream)['examples'][0]['method'] === 'testStreamAfterCurl'
            && reset($stream)['examples'][0]['stream_wait_ns'] === reset($stream)['exposed_ns'] && reset($stream)['exposed_ns'] >= 10_000_000,
            'a stream wait is not the other client\'s');
        $transport = found($r, 'outbound_http');
        $r['findings'] = array_values(array_diff_key($r['findings'], $stream));
        checkBoundary($r, 'outbound_http', 'OutboundHttp', [
            'testCurl' => 1, 'testGuzzle' => 1, 'testGuzzleStream' => 1, 'testLaravel' => 1,
            'testSymfonyMulti' => null, 'testSymfonyNative' => 1, 'testSymfonyNativeSlowBody' => 1, 'testStreamAfterCurl' => 1,
            'testLibraryRetries' => 3, 'testDeliberatePauseBetweenRequests' => 2, 'testRetriesWhileChildRuns' => 3,
        ], $name);
        exact($r['totals'], ['HttpClient' => 14, 'Poll' => 1], $name);
        $retried = ['testLibraryRetries' => 'http_retry', 'testRetriesWhileChildRuns' => 'polling'];
        $http = examples(found($r, 'outbound_http'));
        foreach ($http as $method => $x) {
            $retries = isset($retried[$method]) ? 2 : 0;
            ensure($x['retry_sleeps'] === $retries && $x['retry_sleep_ns'] >= $retries * 20_000_000, "$method: retry back-off");
            ensure($x['exposed_ns'] >= (in_array($method, ['testDeliberatePauseBetweenRequests', 'testStreamAfterCurl'], true) ? 0 : 10_000_000), "$method: missed transport wait");
        }
        // Waiting for a response is transport, whichever function waits, and counts once; waiting for a child is not.
        ensure($http['testSymfonyMulti']['multi_wait_ns'] > 0 && !isset($http['testSymfonyMulti']['stream_wait_ns'])
            && $http['testSymfonyNativeSlowBody']['stream_wait_ns'] >= 10_000_000 && $http['testSymfonyNativeSlowBody']['multi_wait_ns'] === 0,
            'HTTP waits by function');
        $events = $r['totals']['events'];
        ensure(array_sum(array_column($transport, 'exposed_ns')) - array_sum(array_column($transport, 'retry_sleep_ns'))
            === $events['OutboundHttp']['inclusive_ns'] + $events['HttpWait']['inclusive_ns']
            && $r['totals']['layers_ns']['outbound_http'] >= $events['HttpWait']['inclusive_ns'],
            'HTTP waits count once');
        $child = array_filter(found($r, 'hotspot', 'process'), static fn(array $f): bool => ($f['site'] ?? '') === markedSite($name, 'child output'));
        ensure(count($child) === 1 && reset($child)['exposed_ns'] >= 10_000_000, 'a child is still waited for in the process layer');
        // Both retrying cases call one helper: one finding, located in the client that retries.
        $retry = $http['testLibraryRetries']['finding'];
        ensure($retry === $http['testRetriesWhileChildRuns']['finding'] && $retry['cases'] === 2 && siteOf($retry, 'Retries')
            && $retry['packages'] === ['guzzlehttp/guzzle'] && str_contains($retry['advice'], 'MockHandler'),
            'retries grouped by site and package');
        ensure(str_starts_with($retry['advice'], 'Mostly back-off'),
            "retry back-off should dominate: {$retry['retry_sleep_ns']} ns of {$retry['exposed_ns']} ns");
        $packages = static fn(string $method): array => $http[$method]['finding']['packages'] ?? [];
        ensure($packages('testGuzzleStream') === ['guzzlehttp/guzzle'] && $packages('testLaravel') === ['guzzlehttp/guzzle', 'laravel/framework']
            && $packages('testSymfonyNative') === ['symfony/http-client'] && $packages('testCurl') === [], 'client packages');
        ensure(str_contains($http['testLaravel']['finding']['advice'], 'Http::fake()')
            && str_contains($http['testSymfonyNative']['finding']['advice'], 'MockHttpClient'), 'client recipes');
        $expected = $retried + ['testDeliberatePauseBetweenRequests' => 'fixed'];
        $sleep = array_map(static fn(array $x): string => $x['finding']['pattern'], examples(found($r, 'sleep')));
        ensure(array_intersect_key($sleep, $expected) == $expected, 'library retries, a child and a deliberate pause');
        $backoff = examples(found($r, 'sleep'))['testLibraryRetries']['finding'];
        ensure($backoff['packages'][0] === 'guzzlehttp/guzzle' && str_contains($backoff['advice'], 'inside guzzlehttp/guzzle'), 'back-off package');
        $redis = ['testRedisClients' => 4, 'testNoSweep' => 1];
        if (extension_loaded('redis')) {
            $redis['testPhpRedisWhenInstalled'] = 5;
        }
        checkBoundary($r, 'redis', 'Redis', $redis, $name);
        foreach (examples(found($r, 'hotspot', 'redis')) as $method => $x) {
            ensure($x['flush_or_keys_ops'] === ($method === 'testNoSweep' ? 0 : 2), "$method: Redis sweep count");
        }
        ensure(examples(found($r, 'hotspot', 'redis'))['testRedisClients']['finding']['packages'] === ['predis/predis'], 'Predis package');
    },

    'SideEffectsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        checkBoundary($r, 'mailer', 'Mailer', ['testLaravelMailer' => 1, 'testSymfonyMailer' => 1], $name);
        checkBoundary($r, 'blade', 'Blade', ['testBlade' => 2], $name);
        checkBoundary($r, 'bus', 'Bus', ['testInlineBus' => 2, 'testSyncQueue' => 2, 'testRetriesInsideJob' => 1], $name);
        $bus = examples(found($r, 'hotspot', 'bus'));
        ensure($bus['testRetriesInsideJob']['nested_sleep_ns'] >= 40_000_000 && !$bus['testInlineBus']['nested_sleep_ns']
            && !$bus['testSyncQueue']['nested_sleep_ns'], 'sleep nested in a job');
        ensure(str_starts_with($bus['testRetriesInsideJob']['finding']['advice'], 'Mostly sleep inside these calls'), 'nested sleep advice');
        $sleep = found($r, 'sleep');
        ensure(count($sleep) === 1 && $sleep[0]['pattern'] === 'http_retry' && array_keys(examples($sleep)) === ['testRetriesInsideJob'],
            'retry inside a job');
        ensure(examples(found($r, 'hotspot', 'mailer'))['testSymfonyMailer']['finding']['packages'] === ['symfony/mailer'], 'mailer package');
        // Testbench scans its configuration on every boot: boot time, not a scan the tests chose.
        ensure(!found($r, 'hotspot', 'filesystem_scan') && calls($r['totals'], 'FilesystemScan') === 0
            && $r['totals']['layers_ns']['laravel_app'] > 0, 'framework boot scans are boot time');
    },

    'IsolatedFixtureTest' => static function (string $raw, string $name): void {
        $world = found(validate($name, $raw, 6), 'repeated_fixture_world');
        $x = $world[0]['examples'][0] ?? [];
        ensure(count($world) === 1 && $world[0]['cases'] === 3 && $x['method'] === 'testSameA' && $x['shared_cases'] === 3
            && $x['processes'] === 1 && $x['setup_sql_ops'] === 30001, 'one serial setup shape, distinct controls');
    },

    'LaravelCascadeTest' => static function (string $raw, string $name): void {
        checkCascades(validate($name, $raw, 5), 'Cascade', 8, 11, [
            'testThreeLevelCascadeInsertsParentsFirst' => [1, 2, 3],
            'testCascadeRepeatsPerRow' => [1, 6, 3],
            'testRepeatedChildren' => [2, 3, 2],
        ], 'recycle()');
    },

    // A loop of separate builds is the file's factory loop; one batch, a short loop and a cascading loop are not.
    'LaravelFactoryLoopTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        checkFactoryLoop($r, $name, 70, 25, 'testLoopOfCreates', 'laravel', '->raw()');
        ensure(array_column(examples(found($r, 'factory_cascade')), 'method') === ['testLoopThatCascades'],
            "$name: the cascading loop stays a cascade");
    },
    'FoundryFactoryLoopTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        checkFactoryLoop($r, $name, 30, 0, 'testManyFlatCreates', 'foundry', 'flush_after()');
        ensure(!found($r, 'factory_cascade'), "$name: flat builds are no cascade");
    },

    // The flushes inside a cascade are the growing unit of work: it ranks first, and the cascade says so.
    'FlushCascadeTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $cascade = found($r, 'factory_cascade');
        $growth = found($r, 'growing_managed_set');
        $x = $cascade[0]['examples'][0] ?? [];
        ensure(count($cascade) === 1 && count($growth) === 1 && $x['top_level'] === 300 && $x['nested'] === 300, 'one cascade, one growing set');
        $kinds = array_column($r['findings'], 'kind');
        ensure(array_search('growing_managed_set', $kinds, true) < array_search('factory_cascade', $kinds, true), 'the growing set ranks first');
        $layers = $r['totals']['layers_ns'];
        $scans = $cascade[0]['nested_scan_ns'];
        ensure(2 * $scans >= $cascade[0]['exposed_ns'] && $scans <= $layers['managed'] + $layers['scan_other']
            && $scans === $r['totals']['factory_profile']['cascade_scan_ns'], 'flush scans inside the builds');
        // The scan's own loop and inserts grow with the set too: no "no cause found" scan_other beside it.
        ensure($growth[0]['exposed_ns'] > $layers['managed'] && $growth[0]['exposed_ns'] <= $layers['managed'] + $layers['scan_other']
            && !found($r, 'hotspot', 'scan_other') && !found($r, 'hotspot', 'managed'), 'the growing set covers its whole scans');
        ensure(str_starts_with($cascade[0]['advice'], 'Most of this time is Doctrine flush scans')
            && str_contains($cascade[0]['advice'], 'flush_after()') && !str_contains($cascade[0]['advice'], 'Story'), 'flush recipe');
    },

    // Sleeps and lazy loads at their costliest line; SQL past the DBAL middleware that carried it.
    'CallSiteTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        // Boundaries and processes name their slowest call, not the first one.
        $located = static fn(string $layer): array => array_values(array_filter(found($r, 'hotspot', $layer),
            static fn(array $f): bool => !isset($f['top_files'])));
        $kdf = $located('crypto_kdf');
        ensure(count($kdf) === 1 && $kdf[0]['site'] === markedSite($name, 'kdf') && $kdf[0]['calls'] === 3, 'slowest boundary call');
        $process = $located('process');
        ensure(count($process) === 1 && $process[0]['site'] === markedSite($name, 'process'), 'slowest process wait');
        $sleep = found($r, 'sleep');
        ensure(count($sleep) === 1 && $sleep[0]['site'] === markedSite($name, 'sleep') && $sleep[0]['calls'] === 31, 'costliest sleep line');
        $lazy = found($r, 'lazy_loading');
        ensure(count($lazy) === 1 && $lazy[0]['site'] === markedSite($name, 'lazy') && $lazy[0]['calls'] === 200, 'costliest lazy-load line');
        $reads = examples(found($r, 'repeated_reads'))['testReadsThroughAnApplicationMiddleware']['finding'] ?? [];
        ensure(($reads['site'] ?? '') === markedSite($name, 'reads') && $reads['peak_select_count'] === 12
            && $reads['packages'] === ['doctrine/dbal'], 'reads located past the middleware');
    },

    'FoundryCascadeTest' => static function (string $raw, string $name): void {
        checkCascades(validate($name, $raw, 3), 'FoundryCascade', 7, 8, [
            'testThreeLevelCascade' => [1, 2, 3],
            'testCascadeRepeatsPerObject' => [3, 6, 3],
        ], 'Story');
    },

    'DoctrineReadsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        checkReads($r, 'body', 'DoctrineLazyLoad', ['testCollections', 'testProxies', 'testProxyGetter', 'testGetterThroughPropertyAccess'],
            $name, 'JOIN FETCH');
        $loads = examples(found($r, 'lazy_loading'));
        ensure($loads['testProxyGetter']['finding']['site'] === markedSite($name, 'getter'), 'caller of the entity getter');
        $via = $loads['testGetterThroughPropertyAccess']['finding'];
        ensure($via['site'] === markedSite($name, 'accessor') && in_array('symfony/property-access', $via['packages'], true),
            'getter caller and intervening Composer package');
        ensure($loads['testProxies']['finding']['site'] === markedSite($name, 'direct'), 'direct proxy property access');
        foreach (found($r, 'lazy_loading') as $f) {
            ensure($f['packages'][0] === 'doctrine/orm' && $f['framework'] === 'doctrine', "$name: lazy loads inside Doctrine");
        }
    },

    // A lazy load in a fiber overlaps one in the case's own context: the overlap counts once, so lazy time stays within the case.
    'LazyFiberTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        exact($t, ['LazyLoad' => 2, 'Sleep' => 2], $name);
        $lazy = found($r, 'lazy_loading');
        $sleep = $t['events']['Sleep']['inclusive_ns'];
        // The only lazy event is Eloquent's. Its inclusive counter measures the same union independently,
        // without guessing how long the relationship code around the two sleeps took.
        ensure(count($lazy) === 1 && $lazy[0]['calls'] === 2 && $lazy[0]['exposed_ns'] >= $sleep
            && $lazy[0]['exposed_ns'] === $t['events']['LazyLoad']['inclusive_ns'] && $lazy[0]['exposed_ns'] <= $t['wall_ns'], "$name: lazy time is a union");
    },

    'LaravelReadsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        checkReads($r, 'request', 'LazyLoad', ['testLazyRequest'], $name, 'with()');
        ensure(found($r, 'lazy_loading')[0]['packages'] === ['laravel/framework'], "$name: lazy loads inside Eloquent");
    },

    'DepthTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        ensure($r['excluded'][0]['reason'] === 'depth', 'depth overflow reported');
        ensure($r['slowest'][0]['method'] === 'testRecovered', 'case after overflow preserved');
        exact($r['totals'], ['Setup' => 1, 'Sleep' => 1], $name);
    },

    'CpuTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $ms = static fn(int $ns): float => $ns / 1e6;
        foreach ($r['slowest'] as $case) {
            [$wall, $cpu, $children] = array_map($ms, [$case['wall_ns'], $case['cpu_ns'], $case['child_cpu_ns']]);
            // Each case uses 200 ms of CPU, waits 300 ms, or both. The kernel's two CPU accounts differ by a few ms.
            [$computes, $waits, $child] = ['testComputes' => [true, false, false], 'testWaits' => [false, true, false],
                'testChildComputes' => [false, false, true], 'testComputesAndWaits' => [true, true, false]][$case['method']];
            ensure($computes ? $cpu > 180 : $cpu < 100, "$name: {$case['method']} used $cpu ms of CPU");
            ensure($child ? $children > 180 : $children === 0.0, "$name: {$case['method']} has $children ms of CPU in child processes");
            ensure($cpu < $wall + 1 && (!$waits || $wall - $cpu > 290), "$name: {$case['method']} used $cpu ms of CPU in $wall ms");
        }
        foreach (['cpu_ns', 'child_cpu_ns'] as $cpu) {
            ensure(array_sum(array_column($r['slowest'], $cpu)) === $r['totals'][$cpu], "$name: $cpu of the cases does not add up");
        }
    },

    'IsolationTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        ensure($r['excluded'][0]['reason'] === 'process_isolation', 'isolated test reported');
        ensure($r['slowest'][0]['method'] === 'testInProcess', 'serial test preserved');
    },

    'RecoveryTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $t = $r['totals'];
        ensure($t['invalid_tests'] === 1 && count($r['excluded']) === 1, 'one excluded case');
        $bad = $r['excluded'][0];
        ensure($bad['case_index'] === 2 && $bad['method'] === 'testTooManyFibers' && $bad['reason'] === 'fiber', 'excluded identity');
        exact($t, ['Setup' => 2, 'Teardown' => 2, 'Sleep' => 3], $name);
        $byIndex = array_column($r['slowest'], 'method', 'case_index');
        ensure($byIndex[1] === 'testBefore' && $byIndex[3] === 'testAfter', 'valid neighbors preserved');
        // Close exposures can swap places on a loaded host: compare the set.
        $sleeps = array_keys(examples(found($r, 'sleep')));
        sort($sleeps);
        ensure($sleeps === ['testAfter', 'testBefore'], 'invalid metrics did not leak');
    },

    // Fibers switch in setUp, the body and tearDown, nest, throw and outlive a case: every case still counts.
    'FiberTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        $t = $r['totals'];
        exact($t, ['Setup' => 7, 'Teardown' => 7, 'Sleep' => 33, 'FixtureConvention' => 5], $name);
        // A suspended loader is not running: the body's 200 ms sleep while it waits is not its time.
        // Its own sleeps add up to 9 ms; the bound leaves room for slow timers.
        $loader = $t['events']['FixtureConvention']['inclusive_ns'];
        ensure($t['layers_ns']['fixture_convention'] > 0 && $loader <= $t['layers_ns']['fixture_convention'] + $t['layers_ns']['sleep']
            && $loader < 100_000_000, "$name: loader time includes its suspension");
        ensure($t['events']['Sleep']['inclusive_ns'] === $t['layers_ns']['sleep'], "$name: sleep time");
    },

    // Each hook keeps the part of the statement that ran while it was open, so both cases stay valid.
    'FiberResetTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $resets = found($r, 'destructive_db_reset');
        ensure(count($resets) === 1 && $resets[0]['examples'][0]['ddl_ops'] === 1, "$name: the suspended reset");
    },

    // A base class and a trait that every file of a directory runs, Testbench calling the trait's setUp and tearDown.
    'Lifecycle' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $hooks = array_column(found($r, 'shared_lifecycle'), null, 'site');
        $seed = $hooks[markedSite('Lifecycle/SeedsCatalog', 'seed')] ?? [];
        $base = $hooks[markedSite('Lifecycle/ApiTestCase', 'base')] ?? [];
        $unseed = $hooks[markedSite('Lifecycle/SeedsCatalog', 'unseed')] ?? [];
        // A pass-through tearDown keeps only its own few microseconds; OrdersTest's own setUp runs for one file only.
        $passthrough = $hooks[markedSite('Lifecycle/ApiTestCase', 'passthrough')]['exposed_ns'] ?? 0;
        unset($hooks[markedSite('Lifecycle/ApiTestCase', 'passthrough')]);
        ensure(count($hooks) === 3 && $seed && $base && $unseed && $passthrough < 1_000_000, "$name: shared hooks");
        foreach ([$seed, $base, $unseed] as $hook) {
            ensure($hook['cases'] === 4 && $hook['files'] === 2 && $hook['framework'] === 'laravel', "$name: cases and files of a hook");
        }
        ensure($seed['scope'] === 'setup' && $seed['unused_db_cases'] === 2 && array_unique(array_column($seed['examples'], 'sql_ops')) === [51]
            && str_contains($seed['advice'], 'in 2 of those cases it runs SQL'), "$name: the seed is unused by one file");
        // The base setUp's own loop, not the application boot nor the trait it calls.
        ensure($base['scope'] === 'setup' && $base['unused_db_cases'] === 0 && 2 * $base['phase_ns'] > $base['exposed_ns']
            && $base['exposed_ns'] + $seed['exposed_ns'] <= $r['totals']['setup_ns'], "$name: net hook time");
        ensure($unseed['scope'] === 'teardown' && !isset($unseed['unused_db_cases']) && $unseed['nested_sleep_ns'] >= 12_000_000
            && str_starts_with($unseed['advice'], 'Mostly sleep inside this hook'), "$name: teardown hook sleeps");
        $rank = static fn(string $kind, ?string $site = null): int|false => array_search(true, array_map(static fn(array $f): bool
            => $f['kind'] === $kind && ($site === null || ($f['site'] ?? null) === $site), $r['findings']), true);
        ensure($rank('sleep') !== false && $rank('shared_lifecycle', $unseed['site']) > $rank('sleep'), "$name: a hook ranks after the sleep inside it");
        ensure($unseed['nested_reset_ns'] === 0 && $base['nested_reset_ns'] === 0, "$name: hooks without a manual reset keep their weight");
    },

    // A shared tearDown that rebuilds a table: the reset finding ranks first, the hook only on what is left.
    'SharedReset' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $hooks = found($r, 'shared_lifecycle');
        $resets = found($r, 'destructive_db_reset');
        $site = markedSite('SharedReset/ResetsTables', 'reset');
        ensure(count($hooks) === 1 && $hooks[0]['site'] === $site && $hooks[0]['scope'] === 'teardown' && $hooks[0]['cases'] === 4
            && $hooks[0]['files'] === 2, "$name: the shared tearDown");
        ensure(count($resets) === 1 && $resets[0]['cases'] === 4 && $resets[0]['examples'][0]['ddl_ops'] === 2, "$name: the manual reset");
        $hook = $hooks[0];
        // The rebuild is most of the hook, and exactly part of the reset: the hook keeps its exposure, not its weight.
        ensure($hook['nested_reset_ns'] <= $resets[0]['exposed_ns'] && 10 * $hook['nested_reset_ns'] >= 9 * $hook['exposed_ns']
            && $hook['nested_reset_ns'] < $hook['exposed_ns'], "$name: the reset inside the hook");
        $kinds = array_column($r['findings'], 'kind');
        ensure(array_search('destructive_db_reset', $kinds, true) < array_search('shared_lifecycle', $kinds, true)
            && \Dawdle\weight($hook, []) < \Dawdle\weight($resets[0], []) / 5, "$name: the reset ranks before the hook");
    },

    // 64 setUp hooks fit one case's table; one more clips that case only, and only for shared hooks.
    'HookTable' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        ensure($r['totals']['clipped_limits'] === ['lifecycle_hooks' => 1] && $r['totals']['events']['Setup']['calls'] >= 129,
            "$name: one case past the hook table");
    },

    // Two root factories of two files create the same child: it is one shared dependency, beside each root's cascade.
    'SharedChild' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $cascades = found($r, 'factory_cascade');
        $child = array_values(array_filter($cascades, static fn(array $f): bool => ($f['scope'] ?? null) === 'child'));
        $roots = array_column(array_filter($cascades, static fn(array $f): bool => !isset($f['scope'])), 'factory');
        sort($roots);
        ensure($roots === ['Dawdle\\Tests\\SharedChild\\CommentFactory', 'Dawdle\\Tests\\SharedChild\\PostFactory'], "$name: one cascade per root");
        ensure(count($child) === 1 && $child[0]['factory'] === 'Dawdle\\Tests\\SharedChild\\UserFactory' && $child[0]['cases'] === 2
            && $child[0]['files'] === 2 && str_contains($child[0]['advice'], 'recycle()')
            && array_column($child[0]['examples'], 'nested') === [3, 3], "$name: the shared child factory");
        ensure($child[0]['exposed_ns'] < array_sum(array_column($cascades, 'exposed_ns')) - $child[0]['exposed_ns'],
            "$name: the child's time is part of its roots' cascades");
    },

    // tests/Pest.php hooks for one directory: every file there runs them.
    'PestLifecycle' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $hooks = array_column(found($r, 'shared_lifecycle'), null, 'site');
        $before = $hooks[markedSite('Pest', 'before')] ?? [];
        $after = $hooks[markedSite('Pest', 'after')] ?? [];
        ensure(count($hooks) === 2 && $r['totals']['pest_tests'] === 4, "$name: Pest hooks");
        ensure($before['scope'] === 'setup' && $before['cases'] === 4 && $before['files'] === 2 && $before['unused_db_cases'] === 2
            && str_contains($before['advice'], '->in()'), "$name: beforeEach for one directory");
        ensure($after['scope'] === 'teardown' && $after['cases'] === 4 && $after['nested_sleep_ns'] >= 8_000_000, "$name: afterEach");
    },

    // Rows of one data set share a method: PHPUnit names the case without its data and Pest runs every row through one generated method.
    'DatasetChurn' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 33);
        $churn = found($r, 'dataset_churn');
        ensure(count($churn) === 1 && $churn[0]['site'] === '../../integration/DatasetChurn/ChurnTest.php::testRowsRepeatTheSetUp'
            && $churn[0]['cases'] === 12 && $churn[0]['files'] === 1 && $churn[0]['body_sql_ops'] === 0 && $churn[0]['body_requests'] === 0
            && $churn[0]['exposed_ns'] * 10 >= 6 * $churn[0]['wall_ns'] && $churn[0]['examples'][0]['case_index'] === 1
            && str_contains($churn[0]['advice'], 'runs 12 rows'), "$name: twelve rows repeat the setUp, nine rows and heavy bodies do not");
    },
    'PestDatasetChurn' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 12);
        $churn = found($r, 'dataset_churn');
        ensure($r['totals']['pest_tests'] === 12 && count($churn) === 1 && $churn[0]['cases'] === 12
            && str_ends_with($churn[0]['site'], '/PestDatasetChurn/ChurnTest.php::__pest_evaluable_it_repeats_the_setup_for_every_row')
            && $churn[0]['exposed_ns'] * 10 >= 6 * $churn[0]['wall_ns'], "$name: every Pest row groups under one method");
    },

    // Positive: growing identity map, repeated SQL, sleeps and GC. Negative: the flat dataset adds no growth case.
    'ObservationTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $t = $r['totals'];
        ensure(
            $t['growth_cases'] === 1 && $t['scans'] === 80 && $t['visits'] === 780 && $t['revisited'] === 741
            && $t['sleeps'] === 2 && $t['gc_calls'] >= 2 && $t['sql_repeats'] >= 78,
            "$name: unexpected observation totals",
        );
        if ($r['min_ms'] == 0) {
            $growth = found($r, 'growing_managed_set');
            ensure(count($growth) === 1 && $growth[0]['cases'] === 1 && str_ends_with($growth[0]['file'], "$name.php"),
                "$name: growth must be reported for exactly one case");
            ensure(array_sum(array_column(found($r, 'sleep'), 'cases')) === 2, "$name: both sleeps must be reported");
        }
    },

    'AdapterTest' => static function (string $raw, string $name): void {
        $t = validate($name, $raw, 3)['totals'];
        foreach (['foundry', 'alice', 'data_fixtures'] as $adapter) {
            ensure($t['fixtures_inclusive_ns'][$adapter] > 0, "$name: adapter $adapter not observed");
        }
        ensure($t['fixtures_inclusive_ns']['fixture_convention'] === 0, "$name: unexpected fallback classification");
        ensure($t['sql_ops'] === 3, "$name: expected 3 SQL operations, got {$t['sql_ops']}");
    },

    'ToolsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        positive($t, ['ProphecyCreate', 'ProphecyExpect', 'ProphecyVerify', 'Hasher', 'PasswordVerify'], $name);
        ensure($t['sql_ops'] === 0 && $t['pest_tests'] === 0, "$name: unexpected SQL or Pest cases");
        $hash = found($r, 'password_hashing');
        // Through the framework's hasher: one finding for the scope, the call site on its example, and the cost it used.
        ensure(count($hash) === 1 && $hash[0]['framework'] === 'symfony' && !isset($hash[0]['site']) && !isset($hash[0]['packages'])
            && siteOf($hash[0]['examples'][0], $name) && $hash[0]['max_cost'] === 4 && !isset($hash[0]['max_time_cost'])
            && str_starts_with($hash[0]['advice'], 'Observed bcrypt cost 4 in tests. That is already the lowest')
            && !str_contains($hash[0]['advice'], 'BCRYPT'), "$name: Symfony hasher recipe");
    },

    // Positive: repeated factory reads in the first case. Negative: write-only second case reports none.
    'EcosystemTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $t = $r['totals'];
        exact($t, [
            'FactoryItem' => 13, 'DatabaseTransactions' => 2, 'FactoryBcrypt' => 13, 'Bcrypt' => 1,
            'FactoryArgon' => 1, 'PasswordVerify' => 2, 'Faker' => 13, 'MockCreate' => 1,
            'MockExpect' => 1, 'MockCheck' => 1, 'Request' => 1,
        ], $name);
        ensure(calls($t, 'MockVerify') > 0 && $t['http_ns'] > 0 && $t['pest_tests'] === 0, "$name: Mockery or Testbench request not observed");
        $reads = found($r, 'repeated_reads');
        ensure(
            count($reads) === 1 && $reads[0]['scope'] === 'factory' && $reads[0]['examples'][0]['method'] === 'testReadsWithinFactory'
            && $reads[0]['peak_select_count'] === 6 && $t['factory_peak_select_count'] === 6,
            "$name: repeated factory reads must be reported for the reading case only",
        );
        $hashing = array_column(found($r, 'password_hashing'), null, 'scope');
        $factoryHash = $hashing['factory'];
        // Factory bcrypt at rounds 4 and an Argon2id state at time 2: both work factors, and the recipe for the Argon settings.
        ensure($factoryHash['cases'] === 2 && !isset($factoryHash['site']) && siteOf($factoryHash['examples'][0], $name)
            && $factoryHash['max_cost'] === 4 && $factoryHash['max_time_cost'] === 2
            && str_starts_with($factoryHash['advice'], 'Observed bcrypt cost 4 in tests. Observed Argon2 time_cost 2 in tests.')
            && str_contains($factoryHash['advice'], 'BCRYPT_ROUNDS') && str_contains($factoryHash['advice'], 'static::$password'),
            "$name: factory hashing recipe");
        // Hash::make() in one case, only Hash::check() in the other: one finding, and the call site on the example that hashed.
        $hashed = array_column(examples([$hashing['app']]), 'site', 'method');
        ensure($hashing['app']['cases'] === 2 && $hashing['app']['max_cost'] === 4 && !isset($hashing['app']['max_time_cost'])
            && array_keys($hashed) === ['testRepeatedWritesOnly'] && siteOf(['site' => $hashed['testRepeatedWritesOnly']], $name),
            "$name: application hashing cost");
    },

    'MigrationsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        exact($t, ['DatabaseMigrations' => 1], $name);
        ensure(!found($r, 'destructive_db_reset'), 'migration trait is not a manual reset');
        // The reset owns its statements and its command: neither is the application's SQL or process time.
        ensure($t['sql_ops'] > 0 && calls($t, 'Spawn') > 0 && $t['layers_ns']['pdo'] === 0 && $t['layers_ns']['process'] === 0
            && $t['layers_ns']['database_reset'] >= 20_000_000 && !found($r, 'hotspot', 'process') && !found($r, 'slow_sql'),
            'reset work is charged to the reset');
    },

    // Laravel loads a schema dump before migrating; the reset owns it, and schema:dump is not advised again.
    'SchemaDumpTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        exact($t, ['Migrate' => 1, 'SchemaLoad' => 1], $name);
        // The dump's statements run inside the migration, so all of the load is reset time.
        ensure($t['events']['SchemaLoad']['inclusive_ns'] > 0
            && $t['layers_ns']['database_reset'] >= $t['events']['SchemaLoad']['inclusive_ns']
            && !found($r, 'destructive_db_reset'), "$name: the dump is the reset's own work");
        foreach ($r['findings'] as $f) {
            ensure(!str_contains($f['advice'], 'schema:dump'), "$name: schema:dump advised although the dump loads");
        }
    },

    // mysqli statements feed the same SQL layer and detectors as PDO's; see MysqliTest.php for the counts.
    'MysqliTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        $t = $r['totals'];
        exact($t, ['Connect' => 6, 'Direct' => 14, 'Prepare' => 19, 'Execute' => 23, 'Fetch' => 32, 'Transaction' => 4], $name);
        // Every statement and prepare is a template call, those of new mysqli_stmt($link, $sql) included.
        ensure($t['sql_ops'] === 37 && $t['sql_template_calls'] === 33 && $t['layers_ns']['pdo'] > 0 && $t['db_without_pdo_tests'] === 0
            && $r['outside']['sql_ops'] === 3, "$name: mysqli statements in and outside the cases");
        ensure($r['database_drivers'] === ['mysqli', 'sqlite'], "$name: drivers " . json_encode($r['database_drivers']));
        $reads = examples(found($r, 'repeated_reads'));
        ksort($reads);
        ensure(array_keys($reads) === ['testConstructedStatementsRepeatReads', 'testObjectApiRepeatsReads']
            && !array_filter($reads, static fn(array $x): bool => $x['finding']['scope'] !== 'body' || $x['finding']['peak_select_count'] !== 6)
            && ($reads['testObjectApiRepeatsReads']['finding']['site'] ?? '') === markedSite($name, 'query')
            && ($reads['testConstructedStatementsRepeatReads']['finding']['site'] ?? '') === markedSite($name, 'construct'),
            "$name: repeated reads through mysqli queries and constructed statements, none for one statement executed six times");
        // A statement that takes a freed TRUNCATE's handle does not inherit it: two truncations, not three.
        $resets = examples(found($r, 'destructive_db_reset'));
        ksort($resets);
        ensure(array_keys($resets) === ['testManualResetInBody', 'testStatementLifecycles']
            && [$resets['testManualResetInBody']['truncate_ops'], $resets['testManualResetInBody']['ddl_ops']] === [1, 2]
            && [$resets['testStatementLifecycles']['truncate_ops'], $resets['testStatementLifecycles']['ddl_ops']] === [2, 0]
            && !array_filter($resets, static fn(array $x): bool => $x['finding']['scope'] !== 'body' || !siteOf($x['finding'], $name)),
            "$name: manual resets, also through prepared statements, got " . json_encode(array_map(static fn(array $x): array
                => [$x['truncate_ops'], $x['ddl_ops']], $resets)));
    },

    // The DSN's scheme, lowercased, and only for a connection that opened.
    'DriverTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 6);
        // The failed mysqli_connect() is a timed connection attempt; new mysqli() alone is none.
        $connects = 5 + (int) extension_loaded('mysqli');
        ensure($r['database_drivers'] === ['sqlite'] && calls($r['totals'], 'Connect') === $connects, "$name: drivers " . json_encode($r['database_drivers']));
    },

    'TruncationTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 3);
        exact($r['totals'], ['DatabaseTruncation' => 3], $name);
        ensure(!found($r, 'destructive_db_reset'), 'truncation trait is not a manual reset');
        // A reset before each test names the trait, not the one migrate:fresh of its first run.
        $reset = found($r, 'hotspot', 'database_reset');
        ensure(count($reset) === 1 && str_contains($reset[0]['advice'], 'DatabaseTruncation ran 3 time(s), once before each test')
            && !str_contains($reset[0]['advice'], 'migrate:fresh'), "$name: the reset hint names DatabaseTruncation");
    },

    'LazyDatabaseTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        ensure($t['ddl_ops'] === 0 && !found($r, 'destructive_db_reset'), 'Laravel reset DDL is not manual');
        exact($t, ['LazyRefresh' => 1, 'RefreshDatabase' => 1, 'MigrateFresh' => 1], $name);
        ensure(
            $t['factory_sql_ops'] === 1 && $t['factory_peak_select_count'] === 1 && !found($r, 'repeated_reads'),
            "$name: reset reads leaked into the factory scope",
        );
    },

    'HookTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        $t = $r['totals'];
        exact($t, ['Setup' => 5, 'Teardown' => 5, 'Body' => 5], $name);
        ensure($t['setup_ns'] === $t['events']['Setup']['inclusive_ns'] && $t['setup_ns'] >= 100_000_000, 'inclusive Before time');
        ensure($t['setup_sql_ops'] === 5 && $t['sql_ops'] === 17, 'exclude manual calls, actions and After from setup');
        $worlds = found($r, 'repeated_fixture_world');
        $world = $worlds[0]['examples'][0];
        ensure($world['shared_cases'] >= 3 && $world['setup_sql_ops'] === 1 && $world['method'] === 'testFixture', 'Before fixture work');
        // The fixture mostly sleeps: the sleep finding names it first.
        $ranked = array_column($r['findings'], 'kind');
        ensure($worlds[0]['nested_sleep_ns'] >= 180_000_000 && str_starts_with($worlds[0]['advice'], 'Mostly sleep inside this setup')
            && array_search('sleep', $ranked, true) < array_search('repeated_fixture_world', $ranked, true), 'sleep inside setup');
    },

    'DoctrineSuiteTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        $map = found($r, 'heavy_identity_map');
        $x = $map[0]['examples'][0] ?? [];
        ensure(count($map) === 1 && $map[0]['cases'] === 1 && $x['method'] === 'testFlushesKeepManagedEntities'
            && str_ends_with($map[0]['file'], "$name.php"), 'clear breaks heavy revisits');
        ensure($x['scans'] === 6 && $x['peak_visits'] === 1000 && $x['revisit_pct'] == 100, 'Doctrine plateau');
        ensure(!found($r, 'growing_managed_set'), 'plateau is not growth');
        $world = found($r, 'repeated_fixture_world')[0]['examples'][0] ?? [];
        // The schema SchemaTool creates in setUp is the reset's own work, not the fixture's.
        ensure(($world['shared_cases'] ?? 0) >= 3 && $world['setup_flushes'] === 1 && $world['setup_sql_ops'] === 1000, 'Doctrine fixture work');
        ensure(!found($r, 'destructive_db_reset') && $r['totals']['layers_ns']['database_reset'] > 0, 'SchemaTool is a reset');
    },

    'DoctrineResetTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        $t = $r['totals'];
        exact($t, ['SchemaTool' => 6, 'OrmPurge' => 1, 'DoctrineMigrate' => 2, 'FoundryReset' => 1], $name);
        ensure($t['layers_ns']['database_reset'] > 0 && $t['ddl_ops'] === 1 && $t['truncate_ops'] === 0, "$name: resets own their DDL");
        $ddl = found($r, 'destructive_db_reset');
        ensure(count($ddl) === 1 && array_keys(examples($ddl)) === ['testManualDdl'], "$name: only hand-written DDL is manual");
        ensure(in_array('foundry', $r['frameworks'], true) && in_array('doctrine', $r['frameworks'], true), "$name: frameworks");
    },

    'RepeatedReadTimeTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $reads = found($r, 'repeated_reads');
        $pdo = current($r['files'])['layers_ns']['pdo'];
        // Half the PDO time is the six repeated fetches; the single read and the old whole-scope total are not.
        ensure(count($reads) === 1 && $reads[0]['peak_select_count'] === 6 && $pdo > 0
            && $reads[0]['exposed_ns'] > 0.3 * $pdo && $reads[0]['exposed_ns'] < 0.8 * $pdo, 'repeated reads time their own fetches');
    },

    'LaravelSuiteTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        ensure($r['frameworks'] === ['laravel'], 'frameworks from hooked events');
        ensure(array_keys(examples(found($r, 'over_booted_test'))) === ['testBootOnly'], 'Laravel SQL and HTTP controls');
        ensure(!found($r, 'kernel_reboot_churn'), 'nested application boot events are not reboots');
        $world = found($r, 'repeated_fixture_world')[0];
        $x = $world['examples'][0];
        ensure($x['shared_cases'] >= 3 && $x['shared_cases'] <= 4 && $x['setup_sql_ops'] === 1001 && $world['framework'] === 'laravel'
            && str_contains($world['advice'], '$seed = true'), 'Eloquent factory setup');
        $schema = found($r, 'destructive_db_reset')[0];
        ensure($schema['scope'] === 'setup' && str_contains($schema['advice'], 'RefreshDatabase'), 'schema built in setUp');
    },

    // Config and routes that load from their files after a process's first boot are what the caching traits remove;
    // Laravel's own scans while it boots are boot time, an application provider's scan keeps its own site.
    'LaravelBootTest' => static fn(string $raw, string $name) => checkLaravelBoot($raw, $name, ['config', 'routes']),
    'LaravelCachedConfigTest' => static fn(string $raw, string $name) => checkLaravelBoot($raw, $name, ['routes']),
    'LaravelCachedBootTest' => static fn(string $raw, string $name) => checkLaravelBoot($raw, $name, []),

    'KernelTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $t = $r['totals'];
        ensure($t['kernel_inits'] === 7, 'Symfony initialization count');
        $hash = examples(found($r, 'password_hashing'))['testBootThenSql'];
        ensure($hash['site'] === markedSite('Support/src/cache/ContainerBuilder', 'service'), 'caller outside the compiled service factory');
        $proxy = examples(found($r, 'sleep'))['testBootThenSql']['finding'];
        ensure($proxy['site'] === markedSite('Support/src/cache/ServiceContainer', 'proxy'), 'skip generated proxies but keep the application container');
        $boots = array_map(static fn(array $x): int => $x['boots'], examples(found($r, 'over_booted_test')));
        ensure(count($boots) === 2 && $boots['testBootsContainerWithColdCache'] === 1 && $boots['testRebootsKernelFiveTimes'] === 5, 'Symfony boot controls');
        $churn = found($r, 'kernel_reboot_churn');
        ensure(count($churn) === 1 && $churn[0]['examples'][0]['kernel_inits'] === 5 && str_contains($churn[0]['advice'], 'disableReboot()'),
            'Symfony reboot churn');
        ensure(!found($r, 'repeated_fixture_world'), 'no fixtures in setup');
        ensure($t['layers_ns']['kernel'] > 0, "$name: kernel layer has no time");
        positive($t, ['Kernel', 'InitContainer'], $name);
        // Each case boots with its own cache directory, so the container is built once per case that boots.
        exact($t, ['Container' => 2, 'BuildContainer' => 3], $name);
        ensure(calls($t, 'Kernel') >= 2, "$name: boot and shutdown must both be observed");
    },

    // Library internals vary by version: only calls through their own hook are exact.
    'ComponentsTest' => static function (string $raw, string $name): void {
        $t = validate($name, $raw, 6)['totals'];
        positive($t, ['Twig', 'Validator', 'Serializer'], $name);
        exact($t, ['Messenger' => 1, 'Recompute' => 1, 'FixtureConvention' => 1, 'DataFixtures' => 0], $name);
        foreach (['twig', 'framework', 'recompute', 'fixture_convention'] as $layer) {
            ensure($t['layers_ns'][$layer] > 0, "$name: $layer layer has no time");
        }
    },

    'CakeOrmTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 3);
        $t = $r['totals'];
        positive($t, ['CakeTable', 'CakeQuery', 'CakeConnection', 'Execute', 'Prepare', 'Fetch'], $name);
        exact($t, ['CakeFixture' => 2], $name);
        ensure($t['layers_ns']['cake_orm'] > 0 && $t['layers_ns']['cake_db'] > 0 && $t['layers_ns']['cake_fixtures'] > 0
            && $r['frameworks'] === ['cakephp'], "$name: Cake layers have no time");
        ensure($t['pest_tests'] === 0 && $t['kernel_inits'] === 0, "$name: unexpected Pest or kernel activity");
    },

    'SqlFloodTest' => static function (string $raw, string $name): void {
        // Only the overflowing case clips; every statement is still counted, and one seen before the limit still repeats.
        $r = validate($name, $raw, 2);
        $t = $r['totals'];
        ensure($t['sql_template_calls'] === 24097 && $t['sql_ops'] === 24097 && $t['sql_repeats'] === 1, "$name: statement counts");
        ensure(!found($r, 'repeated_reads'), "$name: clipped counters make no scoped reads");
        ensure($t['clipped_limits'] === ['sql_templates' => 1], "$name: only the SQL template table clipped");
    },
    // Only Composer names are packages: vendor/bin/.tool is not one, and vendor/acme/sleeper is.
    'VendorPathTest' => static function (string $raw, string $name): void {
        $sleeps = examples(found(validate($name, $raw, 3), 'sleep'));
        $later = $sleeps['testApplicationCallerAfterVendorOnlyCall']['finding'] ?? [];
        ensure(($later['site'] ?? '') === "../../integration/$name.php:24" && $later['packages'] === ['acme/sleeper'],
            "$name: a later application caller replaces a vendor-only site");
        ensure(($sleeps['testPackageBetweenTestAndTool']['finding']['packages'] ?? null) === ['acme/sleeper'], "$name: package missing");
        ensure(!isset($sleeps['testToolWithoutPackage']['finding']['packages']) && siteOf($sleeps['testToolWithoutPackage']['finding'], $name),
            "$name: hidden vendor directory named a package");
    },
    // Real Pest file: every case is a generated Pest case.
    'PestFileTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $t = $r['totals'];
        ensure($t['pest_tests'] === $t['tests'], "$name: every case must be a Pest case");
        exact($t, ['Bcrypt' => 1, 'PasswordVerify' => 1], $name);
        ensure($t['sql_ops'] > 0, "$name: no SQL observed");
        $hash = found($r, 'password_hashing');
        ensure(count($hash) === 1 && siteOf($hash[0], $name) && $hash[0]['max_cost'] === 4, "$name: direct hashing site and cost");
    },
];

[$script, $name, $path] = $argv + [null, null, null];
if ($name === null || $path === null || !isset($checks[$name])) {
    fwrite(STDERR, "Usage: php check.php <" . implode('|', array_keys($checks)) . "> <json-path>\n");
    exit(2);
}
try {
    $raw = file_get_contents($path);
    ensure($raw !== false, "$name: cannot read $path");
    $checks[$name]($raw, $name);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "OK: $name\n";
