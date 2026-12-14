<?php

declare(strict_types=1);

namespace Dawdle;

const TIPS = [
    'sleep' => 'Check the call site for retries or expiry tests before substituting a controllable clock.',
    'destructive_db_reset' => 'Check what needs a clean schema. Consider transaction rollback only after verifying isolation and commit semantics.',
    'sql_lock_or_stall' => 'Inspect lock contention, busy timeouts and query plans. A long PDO call alone does not prove a lock.',
    'profiler_in_test' => 'Disable debug collection or query logging in the test environment unless the test needs it.',
    'over_booted_test' => 'No observed SQL or HTTP. Check whether a unit test can skip boot or database setup.',
    'kernel_reboot_churn' => 'Check repeated application lifecycles. Preserve request isolation when reusing a kernel.',
    'repeated_fixture_world' => 'Consider immutable setUpBeforeClass fixtures. Verify isolation before sharing state.',
    'heavy_identity_map' => 'Check redundant flushes. Batch and clear managed entities only where safe.',
    'gc_thrashing' => 'Check GC frequency and yield. Look for large live object graphs before changing GC.',
    'memory_retention' => 'Check static caches and references surviving teardown. Compare after warm-up.',
    'repeated_sql' => 'Check repeated templates; time includes ALL PDO for this case.',
    'request_repeated_reads' => 'Check whether reads grow with the number of items in this request before assuming N+1.',
    'body_repeated_reads' => 'Rule out repeated assertions, then check whether a loop issues one query per item.',
    'lazy_loading' => 'Inspect relation access at the call site. Compare with eager loading (with() or JOIN FETCH).',
    'growing_managed_set' => 'Try batching fixture writes, then verify parity.',
    'wait_or_spawn' => 'Check child startup and synchronization.',
    'gc' => 'Check retained references before changing GC.',
    'outbound_http' => 'Is live transport intentional? Check Http::fake(), MockHttpClient or Guzzle MockHandler.',
    'redis' => 'Check Redis round trips and keyspace sweeps. Prefer isolated prefixes and targeted cleanup.',
    'crypto_kdf' => 'Check repeated key generation or derivation. Use test-only fixtures, not weaker production settings.',
    'mailer' => 'If delivery is not under test, try Mail::fake() or a null transport.',
    'blade' => 'Check repeated Blade compilation and rendering. Is the compiled view cache being cleared?',
    'bus' => 'If job execution is not under test, try Bus::fake() or Queue::fake().',
    'filesystem_scan' => 'Check repeated directory scans. Can the suite build one file index instead?',
    'kernel' => 'Compare request and container lifetimes.',
    'fixtures' => 'Measure scenario construction separately from the action.',
    'hashing' => 'Separate hash creation, verification and fixture work.',
    'laravel_boot' => 'Compare application refresh and provider boot, not only the test body.',
    'database_reset' => 'Check migration frequency. Verify rollback and isolation before reusing a schema.',
    'factory' => 'Check scenario size, nested factories and persisted rows.',
    'factory_cascade' => 'Inspect nested factory relations. Try for(), recycle() or shared fixtures without losing isolation.',
    'factory_hash' => 'Inspect hash creation inside factories. Never lower production costs.',
    'factory_repeated_reads' => 'Repeated SELECT template inside factories; inspect relations. All factory PDO, not proven N+1.',
    'eloquent' => 'Check model saves, hydration and lazy loads.',
    'faker' => 'Check generator volume and uniqueness retries.',
    'mockery' => 'Compare mock creation with expectations and verification.',
    'prophecy' => 'Inspect doubles and prediction checks.',
    'cake_orm' => 'Check table operations and result materialization.',
    'cake_fixtures' => 'Compare fixture lifetime with ORM work.',
];

/** @param array<string, mixed> $entry */
function tip(string $kind, array $entry): string
{
    if ($kind === 'sleep' && $entry['pattern'] === 'http_retry') {
        return 'A client library backs off between outbound HTTP attempts. Find the failing request (unreachable host, '
            . 'missing credentials or a metadata lookup) before changing delays.';
    }
    if ($kind === 'sleep' && $entry['pattern'] === 'polling') {
        return 'Possible synchronization. Check the wait condition or use notification; do not freeze the clock.';
    }
    if ($kind === 'outbound_http' && 2 * $entry['retry_sleep_ns'] >= $entry['exposed_ns']) {
        return 'Mostly back-off between attempts. Check why requests fail or repeat before faking the transport.';
    }
    if (isset(BOUNDARIES[$kind]) && 2 * $entry['nested_sleep_ns'] >= $entry['exposed_ns']) {
        return 'Mostly sleep inside these calls. Check the sleep and outbound_http signals before faking them.';
    }
    if ($kind === 'destructive_db_reset' && $entry['has_subprocesses']) {
        return 'Child processes may need committed state. Do not assume transactional isolation; check targeted cleanup instead.';
    }
    return TIPS[$kind] ?? '';
}

/**
 * Library back-off between transport attempts is a retry, unless the case also
 * runs or polls a child process: a concurrency test waiting for readiness.
 * Multi-cURL select waits are part of the transfer, not a child.
 * @param array<string, mixed> $m
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @param array<string, int|string> $context
 * @param array<string, mixed>|null $http
 */
function sleepPattern(array $m, array $groups, array $context, ?array $http): string
{
    $children = $m['spawns'] || isset($groups['Wait'])
        || ($groups['Poll']['exclusive'] ?? 0) > ($http['multi_wait_ns'] ?? 0);
    if (!$children && $http && $http['retry_sleep_ns'] && 2 * $http['retry_sleep_ns'] >= $m['layers_ns']['sleep']) {
        return 'http_retry';
    }
    $polling = $m['sleeps'] >= 3 || $context['interleaved'] || isset($groups['Wait']) || isset($groups['Poll']) || $m['spawns'];
    return $polling ? 'polling' : 'fixed';
}

/** Candidate signals of a case: kind => exposed ns.
 * @param array<string, mixed> $m
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @return array<string, int>
 */
function findings(array $m, array $groups): array
{
    $l = $m['layers_ns'];
    $bootMax = 0;
    foreach (BOOT_EVENTS as $e) {
        $bootMax = max($bootMax, $groups[$e]['inclusive'] ?? 0);
    }
    $reset = 0;
    foreach (['RefreshDatabase', 'DatabaseMigrations', 'DatabaseTruncation', 'DatabaseTransactions', 'MigrateFresh', 'Migrate', 'Rollback'] as $e) {
        $reset = max($reset, $groups[$e]['inclusive'] ?? 0);
    }

    return [
        'growing_managed_set' => $m['growth_ns'],
        'sleep' => $l['sleep'], 'wait_or_spawn' => $l['process'],
        'repeated_sql' => $m['peak_template_count'] >= 10 ? $l['pdo'] : 0,
        'kernel' => $l['kernel'], 'hashing' => $l['hasher'],
        'fixtures' => max($m['fixtures_inclusive_ns']),
        // Max avoids adding nested migration/boot calls to their parents.
        'laravel_boot' => $bootMax, 'database_reset' => $reset,
        'factory' => $groups['Factory']['inclusive'] ?? 0, 'factory_hash' => $m['factory_hash_ns'],
        'factory_repeated_reads' => !$m['clipped_tests'] && $m['factory_peak_select_count'] >= 5 ? $m['factory_pdo_ns'] : 0,
        'eloquent' => $l['eloquent'], 'mockery' => $l['mockery'], 'prophecy' => $l['prophecy'], 'faker' => $l['faker'],
        'cake_orm' => $l['cake_orm'], 'cake_fixtures' => $groups['CakeFixture']['inclusive'] ?? 0,
    ];
}

/** @param array<string, mixed> $entry */
function meetsThreshold(string $kind, array $entry, float $minNs): bool
{
    return $entry['exposed_ns'] > 0 && $entry['exposed_ns'] >= $minNs
        && ($kind !== 'sql_lock_or_stall' || ($entry['max_sql_op_ns'] ?? 0) >= $minNs);
}

/** @param array<string, list<array<string, mixed>>> $signals
 * @param array<string, mixed> $entry
 */
function recordSignal(array &$signals, string $kind, array $entry, float $minNs): void
{
    if (!meetsThreshold($kind, $entry, $minNs)) {
        return;
    }
    if (($entry['first_site'] ?? null) === '') {
        unset($entry['first_site']);
    }
    if ($kind === 'sleep' || $kind === 'destructive_db_reset' || $kind === 'profiler_in_test') {
        $entry['recommendation'] = tip($kind, $entry);
    }
    $signals[$kind][] = $entry;
    if (count($signals[$kind]) >= 2 * MAX_PER_SIGNAL) {
        $signals[$kind] = ranked($signals[$kind]);
    }
}

/** @param array<string, list<array<string, mixed>>> $signals
 * @param array{file:string, method:string, case_index:int} $identity
 * @param array<string, mixed> $m
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @param array<string, int|string> $context
 * @param array<string, array<string, mixed>> $leads
 */
function caseSignals(array &$signals, array $identity, array $m, array $groups, array $context, array $leads, float $minNs): void
{
    if ($m['gc_calls']) {
        $calls = $m['gc_calls'];
        $collected = $m['gc_collected'];
        $thrashing = $calls >= 10 || ($calls >= 3 && $collected < 100 * $calls);
        $leads['gc'] = ['exposed_ns' => $m['layers_ns']['gc'], 'gc_calls' => $calls, 'gc_collected' => $collected,
            'collected_per_call' => round($collected / $calls, 2), 'thrashing' => $thrashing, 'peak_mem_bytes' => $m['peak_mem_bytes']];
        if ($thrashing) {
            $leads['gc_thrashing'] = $leads['gc'];
        }
    }
    foreach (findings($m, $groups) as $kind => $ns) {
        if ($ns <= 0 || $ns < $minNs) {
            continue;
        }
        $entry = ['exposed_ns' => $ns];
        switch ($kind) {
            case 'database_reset':
                $entry['events'] = array_intersect_key($m['events'], array_flip(LAYERS['database_reset']));
                break;
            case 'factory_repeated_reads':
                $entry += ['peak_select_count' => $m['factory_peak_select_count'], 'factory_sql_ops' => $m['factory_sql_ops']];
                break;
            case 'hashing':
                if (!empty($context['hashSite'])) {
                    $entry['first_nonfactory_hash_site'] = relative((string) $context['hashSite']);
                }
                break;
            case 'factory_hash':
                if (!empty($context['factoryHashSite'])) {
                    $entry['first_site'] = relative((string) $context['factoryHashSite']);
                }
                break;
            case 'sleep':
                $entry += ['pattern' => sleepPattern($m, $groups, $context, $leads['outbound_http'] ?? null), 'calls' => $m['sleeps'],
                    'max_sleep_ns' => $m['max_sleep_ns'], 'spawns_in_case' => $m['spawns'], 'first_site' => relative((string) $context['sleepSite'])];
                break;
            case 'wait_or_spawn':
                $entry += ['spawns' => $m['spawns'], 'first_site' => relative((string) $context['processSite'])];
                break;
            case 'repeated_sql':
                $entry['peak_template_count'] = $m['peak_template_count'];
                break;
            case 'growing_managed_set':
                $entry += ['scans' => $m['scans'], 'visits' => $m['visits']];
                break;
        }
        $leads[$kind] = ($leads[$kind] ?? []) + $entry;
    }
    foreach ($leads as $kind => $entry) {
        recordSignal($signals, $kind, $identity + $entry, $minNs);
    }
}

/** @param array<string, mixed> $m
 * @param array<string, int|string> $context
 * @param array<string, array<string, mixed>> $leads
 */
function databaseSignals(array $m, array $context, array &$leads): void
{
    $pdo = $m['layers_ns']['pdo'];
    $max = $m['max_sql_op_ns'];
    $stalled = $m['stalled_sql_ns'];
    $stalls = $m['stalled_sql_ops'];
    if ($stalls && $stalled >= .5 * $pdo) {
        $leads['sql_lock_or_stall'] = ['exposed_ns' => $stalled, 'max_sql_op_ns' => $max, 'stalled_ops' => $stalls,
            'total_sql_ops' => timedSqlCalls($m['sql_ops'], $m['events']), 'first_site' => relative((string) $context['stallSite'])];
    }
    if ($m['reset_pdo_ns']) {
        $leads['destructive_db_reset'] = ['exposed_ns' => $m['reset_pdo_ns'], 'ddl_ops' => $m['ddl_ops'],
            'truncate_ops' => $m['truncate_ops'], 'has_subprocesses' => $m['spawns'] > 0 || isset($m['events']['Wait']),
            'first_site' => relative((string) $context['resetSite'])];
    }
    if ($m['layers_ns']['profiler']) {
        $events = array_intersect_key($m['events'], array_flip(LAYERS['profiler']));
        $leads['profiler_in_test'] = ['exposed_ns' => $m['layers_ns']['profiler'], 'collectors' => array_keys($events),
            'calls' => array_sum(array_column($events, 'calls'))];
    }
}
