<?php

declare(strict_types=1);

namespace Dawdle;

/**
 * Library back-off between transport attempts is a retry, unless the case also
 * runs or polls a child process: a concurrency test waiting for readiness.
 * Waiting for an HTTP response is part of the transfer, not a child.
 * @param array<string, mixed> $m
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @param array<string, mixed> $context
 * @param array<string, mixed>|null $http
 */
function sleepPattern(array $m, array $groups, array $context, ?array $http): string
{
    $children = $m['spawns'] || isset($groups['Wait']) || isset($groups['Poll']);
    if (!$children && $http && $http['retry_sleep_ns'] && 2 * $http['retry_sleep_ns'] >= $m['layers_ns']['sleep']) {
        return 'http_retry';
    }
    $polling = $m['sleeps'] >= 3 || $context['interleaved'] || $children || isset($groups['HttpWait']);
    return $polling ? 'polling' : 'fixed';
}

/**
 * The garbage collections of a case that code asked for, by who called
 * gc_collect_cycles(): a library, or a line of the application.
 * @param array<string, mixed> $m
 * @param list<array<string, mixed>> $rows One per application caller.
 * @param int $collected What all of them released.
 * @return array<string, array<string, mixed>>
 */
function requestedCollections(array $m, array $rows, int $collected): array
{
    $time = array_sum(array_column($rows, 'exposed_ns'));
    $calls = array_sum(array_column($rows, 'calls'));
    // A full table of callers loses who asked, never how much.
    if ($m['explicit_gc_ns'] > $m['layers_ns']['gc'] || $m['explicit_gc_calls'] > $m['gc_calls'] || $collected > $m['gc_collected']
        || $time > $m['explicit_gc_ns']
        || (!clipped($m, CLIP_GC) && ($time !== $m['explicit_gc_ns'] || $calls !== $m['explicit_gc_calls']))) {
        throw new \RuntimeException('Unbalanced garbage collection');
    }
    $callers = [];
    // The costliest call of a library gives the example its site.
    foreach (ranked($rows, 'exposed_ns', count($rows)) as $row) {
        $caller = $row['packages'][0] ?? $row['site'] ?? '';
        if (isset($callers[$caller])) {
            $callers[$caller]['calls'] += $row['calls'];
            $callers[$caller]['exposed_ns'] += $row['exposed_ns'];
        } else {
            $callers[$caller] = $row;
        }
    }
    return $callers;
}

/** Split a lead into where it happened and what was measured.
 * @param array<string, mixed> $lead
 * @return array{array<string, mixed>, array<string, mixed>}
 */
function located(array $lead): array
{
    $where = array_intersect_key($lead, array_flip(LOCATION));
    return [$where, array_diff_key($lead, $where)];
}

/**
 * Feed one valid case into the suite findings. Every case with evidence
 * contributes, however small: the threshold applies to the suite total.
 * @param array{file:string, method:string, case_index:int} $identity
 * @param array<string, mixed> $m
 * @param array<string, array{calls:int, exclusive:int, inclusive:int}> $groups
 * @param array<string, mixed> $context
 * @param array<string, array<string, mixed>> $leads Evidence collected while reading the case.
 */
function caseFindings(Findings $findings, array $identity, array $m, array $groups, array $context, array $leads): void
{
    $events = $m['events'];
    $layers = $m['layers_ns'];
    $app = stack('app', $events);
    $emit = static function (string $kind, array $where, string $framework, array $evidence) use ($findings, $identity): void {
        if ($evidence['exposed_ns'] > 0) {
            $findings->observe($kind, $where, $framework, $identity, $evidence);
        }
    };
    if ($layers['sleep']) {
        $pattern = sleepPattern($m, $groups, $context, $leads['outbound_http'] ?? null);
        $emit('sleep', ['pattern' => $pattern] + $context['sleepSite'], $app, ['exposed_ns' => $layers['sleep'],
            'calls' => $m['sleeps'], 'max_sleep_ns' => $m['max_sleep_ns'], 'spawns_in_case' => $m['spawns']]);
    }
    if ($layers['process']) {
        $emit('hotspot', ['layer' => 'process'] + $context['processSite'], 'generic',
            ['exposed_ns' => $layers['process'], 'spawns' => $m['spawns']]);
    }
    if (isset($leads['http_wait'])) {
        // PHP's HTTP streams can belong to any client, so a wait keeps its own place. In the same place, known or not, it is one finding.
        [$where, $wait] = located($leads['http_wait']);
        $request = $leads['outbound_http'] ?? null;
        if ($request !== null && located($request)[0] === $where) {
            $leads['outbound_http'] = ['exposed_ns' => $request['exposed_ns'] + $wait['stream_wait_ns']] + $request + $wait;
        } else {
            $emit('outbound_http', $where, 'generic', $wait + ['exposed_ns' => $wait['stream_wait_ns']]);
        }
    }
    foreach (array_intersect_key($leads, BOUNDARIES) as $layer => $lead) {
        [$where, $evidence] = located($lead);
        if ($layer === 'outbound_http') {
            $emit('outbound_http', $where, 'generic', $evidence);
        } else {
            $emit('hotspot', ['layer' => $layer] + $where, $app, $evidence);
        }
    }
    $hasher = stack('hasher', $events);
    $hashing = ['app' => [$context['hashSite'], $layers['hasher'] - $m['factory_hash_ns']],
        'factory' => [$context['factoryHashSite'], $m['factory_hash_ns']]];
    foreach ($hashing as $scope => [$lead, $ns]) {
        [$where, $costs] = located($lead);
        $emit('password_hashing', ['scope' => $scope] + $where, $hasher, ['exposed_ns' => $ns] + $costs);
    }
    foreach (requestedCollections($m, $context['requestedGc'] ?? [], $context['gcCollected'] ?? 0) as $caller) {
        [$where, $evidence] = located($caller);
        $emit('explicit_gc', $where, $app, $evidence);
    }
    // Collections that PHP starts on its own: the ones that code asks for are explicit_gc, never both.
    $calls = $m['gc_calls'] - $m['explicit_gc_calls'];
    $collected = $m['gc_collected'] - ($context['gcCollected'] ?? 0);
    if ($calls >= 10 || ($calls >= 3 && $collected < 100 * $calls)) {
        $emit('gc_thrashing', [], 'generic', ['exposed_ns' => $layers['gc'] - $m['explicit_gc_ns'], 'gc_calls' => $calls, 'gc_collected' => $collected,
            'collected_per_call' => round($collected / $calls, 2), 'peak_mem_bytes' => $m['peak_mem_bytes']]);
    }
    $orm = stack('orm', $events);
    foreach (['request_reads' => 'request', 'body_reads' => 'body'] as $lead => $scope) {
        if (isset($leads[$lead])) {
            [$where, $evidence] = located($leads[$lead]);
            if ($scope === 'body' && ($pattern ?? null) === 'polling') {
                $evidence['polling_cases'] = 1;
            }
            $emit('repeated_reads', ['scope' => $scope] + $where, $orm, $evidence);
        }
    }
    if (!clipped($m, CLIP_SQL) && $m['factory_peak_select_count'] >= REPEATED_READS) {
        $emit('repeated_reads', ['scope' => 'factory'], stack('factories', $events), ['exposed_ns' => $m['factory_pdo_ns'],
            'peak_select_count' => $m['factory_peak_select_count'], 'sql_ops' => $m['factory_sql_ops']]);
    }
    if (isset($leads['shared_child_factory'])) {
        [$where, $evidence] = located($leads['shared_child_factory']);
        $emit('factory_cascade', $where, stack('factories', $events), $evidence);
    }
    foreach ($context['hooks'] ?? [] as $hook) {
        [$where, $evidence] = located($hook);
        $emit('shared_lifecycle', $where, $app, $evidence);
    }
    $emit('growing_managed_set', ['file' => $identity['file']], 'doctrine',
        ['exposed_ns' => $m['growth_ns'], 'scans' => $m['scans'], 'visits' => $m['visits']]);
    $frameworks = ['lazy_loading' => isset($events['LazyLoad']) ? 'laravel' : 'doctrine', 'factory_cascade' => stack('factories', $events),
        'slow_sql' => 'generic', 'destructive_db_reset' => stack('reset', $events), 'profiler_in_test' => 'generic',
        'heavy_identity_map' => 'doctrine', 'kernel_reboot_churn' => $app, 'over_booted_test' => $app, 'factory_loop' => stack('factories', $events)];
    foreach (array_intersect_key($leads, $frameworks) as $kind => $lead) {
        [$where, $evidence] = located($lead);
        if ($kind === 'heavy_identity_map' || $kind === 'factory_loop') {
            // Like a growing set, a heavy unit of work or a loop of flat builds belongs to the file whose cases share it.
            $where['file'] = $identity['file'];
        }
        $emit($kind, $where, $frameworks[$kind], $evidence);
    }
}

/** @param array<string, mixed> $m
 * @param array<string, mixed> $context
 * @param array<string, array<string, mixed>> $leads
 */
function databaseLeads(array $m, array $context, array &$leads): void
{
    // Profiler time alone also leads here, without a database row and its sites.
    /** @var array<string, mixed> $stall */
    $stall = $context['stallSite'] ?? [];
    /** @var array<string, mixed> $reset */
    $reset = $context['resetSite'] ?? [];
    $stalled = $m['stalled_sql_ns'];
    if ($m['stalled_sql_ops'] && $stalled >= .5 * $m['layers_ns']['pdo']) {
        $leads['slow_sql'] = $stall + ['exposed_ns' => $stalled, 'max_sql_op_ns' => $m['max_sql_op_ns'],
            'stalled_ops' => $m['stalled_sql_ops'], 'total_sql_ops' => timedSqlCalls($m['sql_ops'], $m['events'])];
    }
    if ($m['reset_pdo_ns']) {
        // In the test body, the code under test changes the schema; in setUp or tearDown, the test resets it.
        $scope = 2 * $context['resetBody'] >= $m['reset_pdo_ns'] ? 'body' : 'setup';
        $leads['destructive_db_reset'] = ['scope' => $scope] + $reset + ['exposed_ns' => $m['reset_pdo_ns'], 'ddl_ops' => $m['ddl_ops'],
            'truncate_ops' => $m['truncate_ops'], 'has_subprocesses' => $m['spawns'] > 0 || isset($m['events']['Wait'])];
    }
    if ($m['layers_ns']['profiler']) {
        $events = array_intersect_key($m['events'], array_flip(LAYERS['profiler']));
        $leads['profiler_in_test'] = ['collectors' => array_keys($events), 'exposed_ns' => $m['layers_ns']['profiler'],
            'calls' => array_sum(array_column($events, 'calls'))];
    }
}
