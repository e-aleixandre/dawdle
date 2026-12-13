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
    ensure($t['clipped_tests'] === 0, "$name: clipped cases");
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
        ensure(!str_contains($site, '/vendor/') && preg_match('~^' . preg_quote($lead['file'], '~') . ':[1-9]\d*$~', $site),
            "$method: $kind site");
        ensure($lead['exposed_ns'] > 0, "$method: $kind exposure");
    }
    exact($t, [$event => array_sum(array_column($leads, 'calls'))], $kind);
    if ($kind !== 'outbound_http') {
        ensure(array_sum(array_column($leads, 'exposed_ns')) === $t['events'][$event]['inclusive_ns'], "$kind: inclusive time");
    }
}

$checks = [
    'InfrastructureTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 5);
        checkBoundary($r, 'crypto_kdf', 'CryptoKdf', ['testKeyGenerationAndDerivation' => 3]);
        checkBoundary($r, 'filesystem_scan', 'FilesystemScan', ['testScans' => 3, 'testFinder' => 1]);
        ensure($r['signals']['hashing'][0]['method'] === 'testPasswordHashIsSeparate', 'KDF leaked into hashing');
    },

    'TransportTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 10);
        checkBoundary($r, 'outbound_http', 'OutboundHttp', [
            'testCurl' => 1, 'testGuzzle' => 1, 'testGuzzleStream' => 1, 'testLaravel' => 1,
            'testSymfonyMulti' => null, 'testSymfonyNative' => 1,
        ]);
        exact($r['totals'], ['HttpClient' => 11], $name);
        foreach ($r['signals']['outbound_http'] as $s) {
            ensure($s['exposed_ns'] >= 10_000_000, $s['method'] . ': missed transport wait');
        }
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
        $r = validate($name, $raw, 6);
        checkBoundary($r, 'mailer', 'Mailer', ['testLaravelMailer' => 1, 'testSymfonyMailer' => 1]);
        checkBoundary($r, 'blade', 'Blade', ['testBlade' => 2]);
        checkBoundary($r, 'bus', 'Bus', ['testInlineBus' => 2, 'testSyncQueue' => 2]);
        // Testbench scans configuration during each application boot, even with fakes.
        checkBoundary($r, 'filesystem_scan', 'FilesystemScan', array_fill_keys(array_column($r['slowest'], 'method'), 1));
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

    'LazyDatabaseTest' => static function (string $raw, string $name): void {
        $r = validate($name, $raw, 1);
        $t = $r['totals'];
        exact($t, ['LazyRefresh' => 1, 'RefreshDatabase' => 1, 'MigrateFresh' => 1], $name);
        ensure(
            $t['factory_sql_ops'] === 1 && $t['factory_peak_select_count'] === 1
            && !isset($r['signals']['factory_repeated_reads']) && !isset($r['signals']['body_repeated_reads']),
            "$name: reset reads leaked into the factory scope",
        );
    },

    // Positive: cold-cache boot. Negative: the second case never initializes a container.
    'KernelTest' => static function (string $raw, string $name): void {
        $t = validate($name, $raw, 2)['totals'];
        ensure($t['kernel_inits'] === 1, "$name: expected exactly one container initialization, got {$t['kernel_inits']}");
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
