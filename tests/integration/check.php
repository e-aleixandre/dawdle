<?php

declare(strict_types=1);

/**
 * Validates one Dawdle JSON report against what its integration test must produce.
 *
 * Usage: php check.php <name> <json-path>   e.g. php check.php ObservationTest out.json
 */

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

function signalCount(array $report, string $kind): int
{
    return count($report['signals'][$kind] ?? []);
}

/** Checks shared by every report: contract, accounting and privacy. */
function validate(string $name, string $raw, int $tests): array
{
    $strict = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    ensure($strict instanceof stdClass && ($strict->signals ?? null) instanceof stdClass, "$name: signals must be a JSON object");
    $r = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

    ensure(($r['schema'] ?? null) === 'dawdle/1', "$name: schema must be dawdle/1");
    ensure(array_key_exists('min_ms', $r) && is_numeric($r['min_ms']), "$name: min_ms is missing");
    ensure(($r['runner_exit'] ?? null) === 0, "$name: runner exit status");
    ensure(!str_contains($raw, 'canary') && !str_contains($raw, 'eval()'), "$name: sensitive or generated data in the report");

    ensure(!preg_match('~https?:|tcp:|127\.0\.0\.1|@example\.test~i', $raw), "$name: transport metadata in report");

    $t = $r['totals'];
    ensure($t['tests'] === $tests, "$name: expected $tests cases, got {$t['tests']}");
    ensure($t['invalid_tests'] === (in_array($name, ['RecoveryTest', 'IsolationTest', 'DepthTest'], true) ? 1 : 0), "$name: invalid cases");
    ensure($t['clipped_tests'] === ($name === 'SqlFloodTest' ? 1 : 0), "$name: clipped cases");
    ensure(array_sum(array_column($r['files'], 'tests')) === $t['tests'], "$name: file inventory");
    foreach ([$t, ...array_values($r['files'])] as $v) {
        ensure(array_sum($v['layers_ns']) === $v['wall_ns'], "$name: layers do not add up to wall time");
        ensure(
            $v['factory_peak_select_count'] <= $v['factory_peak_template_count']
            && $v['factory_peak_template_count'] <= $v['peak_template_count']
            && $v['factory_sql_ops'] <= $v['sql_ops'],
            "$name: factory scope exceeds total scope",
        );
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

function checkReads(array $report, string $scope, string $event, array $methods, string $name): void
{
    $t = $report['totals'];
    exact($t, [$event => 6 * count($methods)], $name);
    $other = $scope === 'request' ? 'body' : 'request';
    ensure(!isset($report['signals'][$other . '_repeated_reads']), "$name: reads leaked to $other");
    $reads = $report['signals'][$scope . '_repeated_reads'] ?? [];
    $lazy = $report['signals']['lazy_loading'] ?? [];
    foreach ([$reads, $lazy] as $signals) {
        ensure(count($signals) === count($methods), "$name: wrong number of leads");
        ensure(!array_diff($methods, array_column($signals, 'method')), "$name: wrong methods");
        foreach ($signals as $s) {
            ensure($s['exposed_ns'] > 0 && preg_match("~/$name\\.php:[1-9]\\d*$~", $s['first_site']) === 1, "$name: time or site");
        }
    }
    foreach ($reads as $s) {
        ensure($s['scope'] === $scope && $s['peak_select_count'] === 6 && $s['sql_ops'] === 7, "$name: scoped counts");
    }
    foreach ($lazy as $s) {
        ensure($s['calls'] === 6, "$name: lazy calls");
    }
    ensure(array_sum(array_column($lazy, 'exposed_ns')) === $t['events'][$event]['inclusive_ns'], "$name: inclusive time");
}

function checkCascades(array $report, string $namespace, int $top, int $nested, array $expected): void
{
    $profile = $report['totals']['factory_profile'];
    ensure($profile === current($report['files'])['factory_profile'], "$namespace: per-file profile");
    ensure($profile['top_level'] === $top && $profile['nested'] === $nested && $profile['calls'] === $top + $nested
        && $profile['max_depth'] === 3, "$namespace: profile counts, delegation or batch overhead");
    $leads = $report['signals']['factory_cascade'] ?? [];
    ensure(count($leads) === count($expected), "$namespace: wrong number of cascades");
    ensure($profile['inclusive_ns'] > $profile['cascade_ns'] && $profile['cascade_ns'] === array_sum(array_column($leads, 'exposed_ns')),
        "$namespace: cascade exposure must not include flat builds");
    $byMethod = array_column($leads, null, 'method');
    foreach ($expected as $method => [$roots, $children, $depth]) {
        $s = $byMethod[$method];
        ensure($s['top_level'] === $roots && $s['nested'] === $children && $s['max_depth'] === $depth
            && $s['calls'] === $roots + $children && $s['exposed_ns'] > 0, "$method: logical builds");
        $factory = "Dawdle\\Tests\\$namespace\\";
        $root = $s['by_class'][$factory . ($depth === 3 ? 'StreetFactory' : 'CityFactory')];
        $leaf = $s['by_class'][$factory . 'CountryFactory'];
        ensure($root['inclusive_ns'] === $s['exposed_ns'] && $root['nested'] === 0 && $leaf['inclusive_ns'] > 0
            && $leaf['nested'] === ($depth === 3 ? intdiv($children, 2) : $children), "$method: per-class timing and nesting");
    }
}

/** Every unlisted case is a negative control. Multi-cURL can take several ticks. */
function checkBoundary(array $report, string $kind, string $event, array $expected): void
{
    $t = $report['totals'];
    $leads = array_column($report['signals'][$kind] ?? [], null, 'method');
    ensure(count($leads) === count($expected) && $t['layers_ns'][$kind] > 0, "$kind: missing or unexpected signal");
    foreach ($expected as $method => $calls) {
        $lead = $leads[$method] ?? [];
        ensure(($lead['calls'] ?? 0) > 0 && ($calls === null || $lead['calls'] === $calls), "$method: $kind calls");
        $site = $lead['first_site'] ?? '';
        // Shared helpers are application code too: the caller may be in Support/.
        $files = preg_quote($lead['file'], '~') . '|' . preg_quote(dirname($lead['file']), '~') . '/Support/\w+\.php';
        ensure(!str_contains($site, '/vendor/') && preg_match("~^(?:$files):[1-9]\d*$~", $site),
            "$method: $kind site");
        ensure($lead['exposed_ns'] > 0, "$method: $kind exposure");
    }
    exact($t, [$event => array_sum(array_column($leads, 'calls'))], $kind);
    if ($kind !== 'outbound_http') {
        ensure(array_sum(array_column($leads, 'exposed_ns')) === $t['events'][$event]['inclusive_ns'], "$kind: inclusive time");
    }
}

function checkStall(array $r, string $name): void
{
    $t = $r['totals'];
    ensure(array_column($r['signals']['sql_lock_or_stall'], 'method') === ['testBlockedWriteTimesOut'], "$name: lock and fast control");
    $stall = $r['signals']['sql_lock_or_stall'][0];
    ensure($t['max_sql_op_ns'] >= 250_000_000 && $stall['max_sql_op_ns'] === $t['max_sql_op_ns']
        && $stall['exposed_ns'] === $stall['max_sql_op_ns'] && $stall['stalled_ops'] === 1, "$name: individual SQL timing");
    ensure(str_contains($stall['first_site'], "$name.php:"), "$name: lock site");
    ensure($t['layers_ns']['profiler'] === array_sum(array_column($r['signals']['profiler_in_test'], 'exposed_ns')), "$name: exclusive collection");
}

$checks = [
    'PrepareTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 2);
        $t = $r['totals'];
        exact($t, ['Prepare' => 2, 'Execute' => 1], $name);
        ensure($t['sql_ops'] === 1, 'preparation is not execution');
        $stalls = $r['signals']['sql_lock_or_stall'];
        ensure(array_column($stalls, 'method') === ['testBlockedPrepareTimesOut'], 'blocked prepare only');
        $stall = $stalls[0];
        ensure($stall['total_sql_ops'] === 1 && $stall['stalled_ops'] === 1 && str_contains($stall['first_site'], "$name.php:"), 'prepare stall');
        ensure($stall['exposed_ns'] === $t['max_sql_op_ns'] && $t['max_sql_op_ns'] >= 250_000_000, 'prepare timing');
    },

    'DoctrineDiagnosticsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 13);
        checkStall($r, $name);
        $ddl = array_column($r['signals']['destructive_db_reset'], null, 'method');
        ensure(count($ddl) === 3 && $ddl['testManualDdl']['ddl_ops'] === 5 && !$ddl['testManualDdl']['has_subprocesses'], 'direct and prepared DDL only');
        ensure(str_contains($ddl['testManualDdl']['first_site'], "$name.php:"), 'DDL site');
        $truncate = $ddl['testManualTruncateAttempt'];
        ensure($truncate['truncate_ops'] === 1 && !$truncate['ddl_ops'] && str_contains($truncate['first_site'], "$name.php:"), 'TRUNCATE attempt');
        $reads = $r['signals']['body_repeated_reads'][0];
        ensure($reads['method'] === 'testIndentedStatements' && $reads['sql_ops'] === 5, 'indented reads and savepoints');
        $child = $ddl['testManualDdlWithChild'];
        ensure($child['has_subprocesses'] && !str_contains($child['recommendation'], 'rollback'), 'no blind rollback with a child');
        $debug = array_column($r['signals']['profiler_in_test'], null, 'method');
        ensure(count($debug) === 3 && $debug['testProfilerEnabledCollects']['collectors'] === ['SymfonyProfiler'], 'enabled Symfony profiler only');
        ensure($debug['testDebugMiddlewareCollectsQueries']['collectors'] === ['DoctrineDebug'], 'Symfony Doctrine debug middleware');
        $logging = $debug['testLoggingMiddlewareWrapsConnection'];
        ensure($logging['collectors'] === ['DoctrineLogger'] && $logging['calls'] === 2, 'Doctrine logging middleware');
    },

    'LaravelDiagnosticsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        checkStall($r, $name);
        exact($r['totals'], ['QueryEvent' => 4], $name);
        ensure(array_column($r['signals']['destructive_db_reset'], 'ddl_ops') === [3, 3], 'Laravel direct and prepared DDL');
        $debug = array_column($r['signals']['profiler_in_test'], null, 'method');
        ensure(count($debug) === 2 && $debug['testQueryLogEnabledRecordsManualDdl']['calls'] === 3
            && $debug['testControlWithoutDdl']['collectors'] === ['LaravelQueryLog'], 'query log on/off');
    },

    'RetentionTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 10);
        $entries = $r['signals']['memory_retention'];
        ensure(count($entries) === 1 && $entries[0]['scope'] === 'file' && $entries[0]['cases'] === 9
            && $entries[0]['retained_bytes'] >= (16 << 20), 'sub-threshold allocations accumulate across cases');
    },

    'RuntimeTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        $t = $r['totals'];
        $signals = $r['signals'];
        ensure($t['gc_collected'] >= 200 && $t['gc_calls'] >= 6, 'GC collection counts');
        ensure(array_column($signals['gc_thrashing'], 'method') === ['testLowYield'], 'GC yield control');
        $gc = array_column($signals['gc'], null, 'method');
        ensure($gc['testCollectedCycles']['gc_collected'] >= 200 && !$gc['testCollectedCycles']['thrashing'], 'GC cycles');
        ensure(array_column($signals['memory_retention'], 'method') === ['testRetainedAfterTeardown'], 'teardown control');
        $retained = $signals['memory_retention'][0]['retained_bytes'];
        ensure($retained > (4 << 20) && $t['mem_retained_bytes'] < $retained && $t['peak_mem_bytes'] > $retained, 'memory boundaries');
        $sleep = array_column($signals['sleep'], null, 'method');
        ensure($sleep['testFixedDelay']['pattern'] === 'fixed' && $sleep['testFixedDelay']['max_sleep_ns'] > 0, 'fixed delay');
        ensure($sleep['testPollDatabase']['pattern'] === 'polling' && $sleep['testPollDatabase']['calls'] === 2, 'SQL polling');
        ensure($sleep['testWaitForProcess']['pattern'] === 'polling' && $sleep['testWaitForProcess']['spawns_in_case'] === 1, 'child wait');
        ensure(signalCount($r, 'wait_or_spawn') === 1 && str_contains($signals['wait_or_spawn'][0]['first_site'], 'RuntimeTest.php:'), 'spawn site');
    },

    'InfrastructureTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        checkBoundary($r, 'crypto_kdf', 'CryptoKdf', ['testKeyGenerationAndDerivation' => 3]);
        checkBoundary($r, 'filesystem_scan', 'FilesystemScan', ['testScans' => 3, 'testFinder' => 1]);
        ensure($r['signals']['hashing'][0]['method'] === 'testPasswordHashIsSeparate', 'KDF leaked into hashing');
    },

    'TransportTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 13);
        checkBoundary($r, 'outbound_http', 'OutboundHttp', [
            'testCurl' => 1, 'testGuzzle' => 1, 'testGuzzleStream' => 1, 'testLaravel' => 1,
            'testSymfonyMulti' => null, 'testSymfonyNative' => 1,
            'testLibraryRetries' => 3, 'testDeliberatePauseBetweenRequests' => 2, 'testRetriesWhileChildRuns' => 3,
        ]);
        exact($r['totals'], ['HttpClient' => 13], $name);
        $retried = ['testLibraryRetries' => 'http_retry', 'testRetriesWhileChildRuns' => 'polling'];
        foreach ($r['signals']['outbound_http'] as $s) {
            $retries = isset($retried[$s['method']]) ? 2 : 0;
            ensure($s['retry_sleeps'] === $retries && $s['retry_sleep_ns'] >= $retries * 20_000_000, $s['method'] . ': retry back-off');
            ensure($s['exposed_ns'] >= ($s['method'] === 'testDeliberatePauseBetweenRequests' ? 0 : 10_000_000), $s['method'] . ': missed transport wait');
        }
        $expected = $retried + ['testDeliberatePauseBetweenRequests' => 'fixed'];
        $sleep = array_intersect_key(array_column($r['signals']['sleep'], 'pattern', 'method'), $expected);
        ensure($sleep == $expected, 'library retries, a child and a deliberate pause');
        $redis = ['testRedisClients' => 4, 'testNoSweep' => 1];
        if (extension_loaded('redis')) {
            $redis['testPhpRedisWhenInstalled'] = 5;
        }
        checkBoundary($r, 'redis', 'Redis', $redis);
        foreach ($r['signals']['redis'] as $s) {
            ensure($s['flush_or_keys_ops'] === ($s['method'] === 'testNoSweep' ? 0 : 2), $s['method'] . ': Redis sweep count');
        }
    },

    'SideEffectsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        checkBoundary($r, 'mailer', 'Mailer', ['testLaravelMailer' => 1, 'testSymfonyMailer' => 1]);
        checkBoundary($r, 'blade', 'Blade', ['testBlade' => 2]);
        checkBoundary($r, 'bus', 'Bus', ['testInlineBus' => 2, 'testSyncQueue' => 2, 'testRetriesInsideJob' => 1]);
        $bus = array_column($r['signals']['bus'], 'nested_sleep_ns', 'method');
        ensure($bus['testRetriesInsideJob'] >= 40_000_000 && !$bus['testInlineBus'] && !$bus['testSyncQueue'], 'sleep nested in a job');
        ensure(array_column($r['signals']['sleep'], 'pattern', 'method') === ['testRetriesInsideJob' => 'http_retry'], 'retry inside a job');
        // Testbench scans configuration during each application boot, even with fakes.
        checkBoundary($r, 'filesystem_scan', 'FilesystemScan', array_fill_keys(array_column($r['slowest'], 'method'), 1));
    },

    'IsolatedFixtureTest' => static function (string $raw, string $name): void {
        $world = validate($name, $raw, 6)['signals']['repeated_fixture_world'];
        ensure(count($world) === 1 && $world[0]['method'] === 'testSameA' && $world[0]['shared_cases'] === 3
            && $world[0]['processes'] === 1 && $world[0]['setup_sql_ops'] === 4, 'one serial setup shape, distinct controls');
    },

    'LaravelCascadeTest' => static function (string $raw, string $name): void {
        checkCascades(validate($name, $raw, 5), 'Cascade', 8, 11, [
            'testThreeLevelCascadeInsertsParentsFirst' => [1, 2, 3],
            'testCascadeRepeatsPerRow' => [1, 6, 3],
            'testRepeatedChildren' => [2, 3, 2],
        ]);
    },

    'FoundryCascadeTest' => static function (string $raw, string $name): void {
        checkCascades(validate($name, $raw, 3), 'FoundryCascade', 7, 8, [
            'testThreeLevelCascade' => [1, 2, 3],
            'testCascadeRepeatsPerObject' => [3, 6, 3],
        ]);
    },

    'DoctrineReadsTest' => static function (string $raw, string $name): void {
        checkReads(validate($name, $raw, 5), 'body', 'DoctrineLazyLoad', ['testCollections', 'testProxies'], $name);
    },

    'LaravelReadsTest' => static function (string $raw, string $name): void {
        checkReads(validate($name, $raw, 4), 'request', 'LazyLoad', ['testLazyRequest'], $name);
    },

    'DepthTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        ensure($r['excluded'][0]['reason'] === 'depth', 'depth overflow reported');
        ensure($r['slowest'][0]['method'] === 'testRecovered', 'case after overflow preserved');
        exact($r['totals'], ['Setup' => 1, 'Sleep' => 1], $name);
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
        ensure($bad['case_index'] === 2 && $bad['method'] === 'testFiber' && $bad['reason'] === 'fiber', 'excluded identity');
        exact($t, ['Setup' => 2, 'Teardown' => 2, 'Sleep' => 3], $name);
        $byIndex = array_column($r['slowest'], 'method', 'case_index');
        ensure($byIndex[1] === 'testBefore' && $byIndex[3] === 'testAfter', 'valid neighbors preserved');
        ensure(count($r['signals']['sleep']) === 2, 'invalid metrics did not leak');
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
            ensure(signalCount($r, 'growing_managed_set') === 1, "$name: growth must be reported for exactly one case");
            ensure(signalCount($r, 'sleep') === 2, "$name: both sleeps must be reported");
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
        $t = validate($name, $raw, 1)['totals'];
        positive($t, ['ProphecyCreate', 'ProphecyExpect', 'ProphecyVerify', 'Hasher', 'PasswordVerify'], $name);
        ensure($t['sql_ops'] === 0 && $t['pest_tests'] === 0, "$name: unexpected SQL or Pest cases");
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
        $reads = $r['signals']['factory_repeated_reads'] ?? [];
        ensure(!isset($r['signals']['body_repeated_reads']), "$name: factory reads in body");
        ensure(
            count($reads) === 1 && $reads[0]['method'] === 'testReadsWithinFactory'
            && $reads[0]['peak_select_count'] === 6 && $t['factory_peak_select_count'] === 6,
            "$name: repeated factory reads must be reported for the reading case only",
        );
    },

    'MigrationsTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        exact($r['totals'], ['DatabaseMigrations' => 1], $name);
        ensure(!isset($r['signals']['destructive_db_reset']), 'migration trait is not a manual reset');
    },

    'TruncationTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        exact($r['totals'], ['DatabaseTruncation' => 1], $name);
        ensure(!isset($r['signals']['destructive_db_reset']), 'truncation trait is not a manual reset');
    },

    'LazyDatabaseTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        ensure($t['ddl_ops'] === 0 && !isset($r['signals']['destructive_db_reset']), 'Laravel reset DDL is not manual');
        exact($t, ['LazyRefresh' => 1, 'RefreshDatabase' => 1, 'MigrateFresh' => 1], $name);
        ensure(
            $t['factory_sql_ops'] === 1 && $t['factory_peak_select_count'] === 1
            && !isset($r['signals']['factory_repeated_reads']) && !isset($r['signals']['body_repeated_reads']),
            "$name: reset reads leaked into the factory scope",
        );
    },

    'HookTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        $t = $r['totals'];
        exact($t, ['Setup' => 5, 'Teardown' => 5, 'Body' => 5], $name);
        ensure($t['setup_ns'] === $t['events']['Setup']['inclusive_ns'] && $t['setup_ns'] >= 100_000_000, 'inclusive Before time');
        ensure($t['setup_sql_ops'] === 5 && $t['sql_ops'] === 17, 'exclude manual calls, actions and After from setup');
        $world = $r['signals']['repeated_fixture_world'][0];
        ensure($world['shared_cases'] >= 3 && $world['setup_sql_ops'] === 1 && $world['method'] === 'testFixture', 'Before fixture work');
    },

    'DoctrineSuiteTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        $map = $r['signals']['heavy_identity_map'];
        ensure(count($map) === 1 && $map[0]['method'] === 'testFlushesKeepManagedEntities', 'clear breaks heavy revisits');
        ensure($map[0]['scans'] === 6 && $map[0]['peak_visits'] === 250 && $map[0]['revisit_pct'] == 100, 'Doctrine plateau');
        ensure(!isset($r['signals']['growing_managed_set']), 'plateau is not growth');
        $world = $r['signals']['repeated_fixture_world'][0];
        ensure($world['shared_cases'] >= 3 && $world['setup_flushes'] === 1 && $world['setup_sql_ops'] === 251, 'Doctrine fixture work');
    },

    'LaravelSuiteTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 7);
        ensure(array_column($r['signals']['over_booted_test'], 'method') === ['testBootOnly'], 'Laravel SQL and HTTP controls');
        ensure(!isset($r['signals']['kernel_reboot_churn']), 'nested application boot events are not reboots');
        $world = $r['signals']['repeated_fixture_world'][0];
        ensure($world['shared_cases'] >= 3 && $world['shared_cases'] <= 4 && $world['setup_sql_ops'] === 251, 'Eloquent factory setup');
    },

    'KernelTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 4);
        $t = $r['totals'];
        ensure($t['kernel_inits'] === 7, 'Symfony initialization count');
        $boots = array_column($r['signals']['over_booted_test'], 'boots', 'method');
        ensure(count($boots) === 2 && $boots['testBootsContainerWithColdCache'] === 1 && $boots['testRebootsKernelFiveTimes'] === 5, 'Symfony boot controls');
        ensure(array_column($r['signals']['kernel_reboot_churn'], 'kernel_inits') === [5], 'Symfony reboot churn');
        ensure(!isset($r['signals']['repeated_fixture_world']), 'no fixtures in setup');
        ensure($t['layers_ns']['kernel'] > 0, "$name: kernel layer has no time");
        positive($t, ['Kernel', 'InitContainer'], $name);
        ensure(calls($t, 'Kernel') >= 2, "$name: boot and shutdown must both be observed");
    },

    'CakeOrmTest' => static function (string $raw, string $name): void {
        $t = validate($name, $raw, 2)['totals'];
        positive($t, ['CakeTable', 'CakeQuery', 'CakeConnection', 'Execute', 'Prepare', 'Fetch'], $name);
        ensure($t['layers_ns']['cake_orm'] > 0 && $t['layers_ns']['cake_db'] > 0, "$name: Cake layers have no time");
        ensure($t['pest_tests'] === 0 && $t['kernel_inits'] === 0, "$name: unexpected Pest or kernel activity");
    },

    'SqlFloodTest' => static function (string $raw, string $name): void {
        // Only the overflowing case clips; every statement is still counted, and one seen before the limit still repeats.
        $t = validate($name, $raw, 2)['totals'];
        ensure($t['sql_template_calls'] === 24097 && $t['sql_ops'] === 24097 && $t['sql_repeats'] === 1, "$name: statement counts");
    },
    // Real Pest file: every case is a generated Pest case.
    'PestFileTest' => static function (string $raw, string $name): void {
        $t = validate($name, $raw, 4)['totals'];
        ensure($t['pest_tests'] === $t['tests'], "$name: every case must be a Pest case");
        exact($t, ['Bcrypt' => 1, 'PasswordVerify' => 1], $name);
        ensure($t['sql_ops'] > 0, "$name: no SQL observed");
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
