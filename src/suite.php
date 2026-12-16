<?php

declare(strict_types=1);

namespace Dawdle;

/**
 * Net memory each file keeps across its eligible cases, decided once all of
 * them are in: signed deltas let a later cleanup cancel earlier growth. Its
 * time is the cycle collector's in those cases, the only cost of retained
 * memory that Dawdle measures. One finding per file; its largest contributor
 * is the example.
 */
final class MemorySeries
{
    private const CASE_BYTES = 4 * 1024 * 1024;
    private const FILE_BYTES = 16 * 1024 * 1024;

    /** @var array<string, array<string, mixed>> */
    private array $files = [];

    /** @param array{file:string, method:string, case_index:int} $identity
     * @param array<string, mixed> $m
     */
    public function observe(array $identity, array $m): void
    {
        if ($identity['case_index'] === 1 || isset($m['events']['Compile']) || ($m['events']['Autoload']['calls'] ?? 0) >= 50) {
            return;
        }
        $bytes = $m['mem_retained_bytes'];
        $this->files[$identity['file']] ??= ['retained_bytes' => 0, 'peak_mem_bytes' => 0, 'gc_ns' => 0, 'largest' => 0, 'cases' => 0];
        $series = &$this->files[$identity['file']];
        $series['retained_bytes'] += $bytes;
        $series['gc_ns'] += $m['layers_ns']['gc'];
        $series['peak_mem_bytes'] = max($series['peak_mem_bytes'], $m['peak_mem_bytes']);
        ++$series['cases'];
        if ($bytes > $series['largest']) {
            $series['largest'] = $bytes;
            $series['witness'] = $identity;
        }
    }

    /** A file qualifies when one case grew by 4 MiB and the file still keeps that much, or the file keeps 16 MiB. */
    public function finish(Findings $findings): void
    {
        foreach ($this->files as $file => $series) {
            $over = $series['largest'] >= self::CASE_BYTES ? 'case' : 'file';
            if ($series['retained_bytes'] < ($over === 'case' ? self::CASE_BYTES : self::FILE_BYTES) || !$series['gc_ns']) {
                continue;
            }
            $findings->observe('memory_retention', ['file' => $file], 'generic', $series['witness'], ['retained_over' => $over,
                'exposed_ns' => $series['gc_ns'], 'retained_bytes' => $series['retained_bytes'], 'case_retained_bytes' => $series['largest'],
                'peak_mem_bytes' => $series['peak_mem_bytes']], $series['cases']);
        }
    }
}

/** Group by observed work in setUp, never by SQL identities or dataset values.
 * A shared series also groups isolated processes and workers running one class. */
final class FixtureSeries
{
    private const PATTERNS_PER_FILE = 8;

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $files = [];
    /** @var array<string, array<string, int>> Last process seen per pattern. */
    private array $seen = [];
    private int $process = 0;
    private int $offset = 0;

    /** Following cases come from another trace whose indices start after $offset. */
    public function beginProcess(int $offset): void
    {
        ++$this->process;
        $this->offset = $offset;
    }

    /** @param array{file:string, method:string, case_index:int} $identity
     * @param array<string, mixed> $m
     * @param array<string, mixed> $context
     */
    public function observe(array $identity, string $class, array $m, array $context): void
    {
        $setup = (int) $context['scenario'];
        if (!$setup || $setup * 10 < $m['wall_ns'] * 7) {
            return;
        }
        $pattern = implode(':', [$class, $m['setup_sql_ops'], $m['setup_flushes'], $context['setupBuilds'], $context['setupLoads']]);
        $file = $identity['file'];
        $this->files[$file] ??= [];
        $patterns = &$this->files[$file];
        if (!isset($patterns[$pattern])) {
            if (count($patterns) >= self::PATTERNS_PER_FILE) {
                return;
            }
            $identity['case_index'] += $this->offset;
            $framework = stack('factories', $m['events']);
            $patterns[$pattern] = $identity + ['framework' => $framework === 'generic' ? stack('app', $m['events']) : $framework,
                'shared_cases' => 0, 'processes' => 0, 'exposed_ns' => 0, 'nested_sleep_ns' => 0, 'phase' => 'setup',
                'setup_sql_ops' => $m['setup_sql_ops'], 'setup_flushes' => $m['setup_flushes'], 'has_subprocesses' => false];
        }
        $entry = &$patterns[$pattern];
        ++$entry['shared_cases'];
        $entry['exposed_ns'] += $setup;
        $entry['nested_sleep_ns'] += $context['setupSleep'];
        if (($this->seen[$file][$pattern] ?? null) !== $this->process) {
            $this->seen[$file][$pattern] = $this->process;
            ++$entry['processes'];
        }
        if ($m['spawns']) {
            $entry['has_subprocesses'] = true;
        }
    }

    /** One finding per file; each repeated setup shape adds its cases, the first case of each shape is an example. */
    public function finish(Findings $findings): void
    {
        foreach ($this->files as $file => $patterns) {
            foreach ($patterns as $entry) {
                if ($entry['shared_cases'] >= 3) {
                    $identity = ['file' => $file, 'method' => $entry['method'], 'case_index' => $entry['case_index']];
                    $evidence = array_diff_key($entry, $identity + ['framework' => true]);
                    $findings->observe('repeated_fixture_world', ['file' => $file], $entry['framework'], $identity, $evidence,
                        $entry['shared_cases']);
                }
            }
        }
    }
}

/**
 * Rows of one parametrized test, grouped by file and method: the trace names a
 * case without its data set. A method qualifies when its rows spend most of
 * their time booting the app, resetting the database or in setUp and tearDown,
 * which a row repeats whatever its data. Layers are exclusive, so a row's
 * sleeps, hashing and SQL are never in its overhead. A shared series also
 * groups the rows that workers ran apart.
 */
final class DatasetSeries
{
    /** Rows that make a data set, and the share of their time that must be overhead, in tenths. */
    private const ROWS = 10;
    private const OVERHEAD_TENTHS = 6;
    /** Booting or resetting costs milliseconds a row: unit-test rows below it repeat nothing worth sharing. */
    private const MIN_ROW_OVERHEAD_NS = 2_000_000;
    private const WRAPPER_LAYERS = ['laravel_app', 'kernel', 'database_reset', 'setup', 'teardown'];

    /** @var array<string, array{int, int, int, int, int, int, int, string, int}> Per file::method, as ints: a suite has many methods.
     * [rows, wall, wrapper time, body statements, body requests, rows with other body I/O, first case index, framework,
     * database reset time]. */
    private array $methods = [];
    private int $offset = 0;

    /** Following cases come from another trace whose indices start after $offset. */
    public function beginProcess(int $offset): void
    {
        $this->offset = $offset;
    }

    /** @param array{file:string, method:string, case_index:int} $identity
     * @param array<string, mixed> $m
     */
    public function observe(array $identity, array $m): void
    {
        if ($identity['method'] === '?') {
            return;
        }
        $key = $identity['file'] . '::' . $identity['method'];
        $this->methods[$key] ??= [0, 0, 0, 0, 0, 0, $identity['case_index'] + $this->offset, 'generic', 0];
        $row = &$this->methods[$key];
        $events = $m['events'];
        ++$row[0];
        $row[1] += $m['wall_ns'];
        $row[2] += array_sum(array_intersect_key($m['layers_ns'], array_flip(self::WRAPPER_LAYERS)));
        $row[3] += max(0, $m['sql_ops'] - $m['setup_sql_ops']);
        $row[4] += $events['Request']['calls'] ?? 0;
        $row[5] += (int) (($m['layers_ns']['outbound_http'] ?? 0) > 0 || $m['spawns'] > 0 || $m['db_without_pdo_tests'] > 0);
        $row[8] += $m['layers_ns']['database_reset'];
        if ($row[7] === 'generic') {
            $row[7] = stack('app', $events);
        }
    }

    public function finish(Findings $findings): void
    {
        foreach ($this->methods as $site => [$rows, $wall, $wrapper, $sql, $requests, $other, $first, $framework, $reset]) {
            if ($rows < self::ROWS || $wrapper * 10 < self::OVERHEAD_TENTHS * $wall || $wrapper < self::MIN_ROW_OVERHEAD_NS * $rows) {
                continue;
            }
            // A PHP method name holds no colon, so the last separator ends the file.
            $cut = (int) strrpos($site, '::');
            $identity = ['file' => substr($site, 0, $cut), 'method' => substr($site, $cut + 2), 'case_index' => $first];
            $findings->observe('dataset_churn', ['site' => $site], $framework, $identity, ['exposed_ns' => $wrapper, 'wall_ns' => $wall,
                'body_sql_ops' => $sql, 'body_requests' => $requests, 'body_other_cases' => $other, 'database_reset_ns' => $reset], $rows);
        }
    }
}

/** Keep the costliest contiguous run of heavy revisits, not isolated spikes.
 * @param list<array{visits:int, revisited:int, ns:int}> $scans
 * @return array<string, int|float>|null
 */
function heavyMap(array $scans): ?array
{
    $best = null;
    $count = $peak = $visits = $revisited = $time = 0;
    foreach ($scans as $scan) {
        if ($scan['visits'] < 200 || $scan['revisited'] < .8 * $scan['visits']) {
            $count = $peak = $visits = $revisited = $time = 0;
            continue;
        }
        ++$count;
        $peak = max($peak, $scan['visits']);
        $visits += $scan['visits'];
        $revisited += $scan['revisited'];
        $time += $scan['ns'];
        if ($count >= 4 && $time > ($best['exposed_ns'] ?? 0)) {
            $best = ['scans' => $count, 'peak_visits' => $peak, 'revisit_pct' => round(100 * $revisited / $visits, 1), 'exposed_ns' => $time];
        }
    }
    return $best;
}

/** @param array<string, mixed> $m
 * @param list<array{visits:int, revisited:int, ns:int}> $scans
 * @param array<string, array<string, mixed>> $leads
 */
function suiteLeads(array $m, array $scans, array &$leads): void
{
    if ($scans && !clipped($m, CLIP_SCANS) && !$m['growth_ns'] && ($map = heavyMap($scans)) !== null) {
        $leads['heavy_identity_map'] = $map;
    }
    $events = $m['events'];
    $layers = $m['layers_ns'];
    // Laravel refresh, bootstrap and boot can all describe one lifecycle.
    $refreshes = $events['AppRefresh']['calls'] ?? 0;
    $boots = $m['kernel_inits'] + max($refreshes, $events['AppBoot']['calls'] ?? 0, $events['AppBootstrap']['calls'] ?? 0);
    $requests = $events['Request']['calls'] ?? 0;
    $bootTime = $layers['kernel'] + $layers['laravel_app'];
    if ($m['kernel_inits'] + $refreshes >= 5) {
        // Builds beyond a cold cache's first mean the reboots find the cached container invalid.
        $leads['kernel_reboot_churn'] = ['exposed_ns' => $bootTime, 'kernel_inits' => $m['kernel_inits'],
            'app_refreshes' => $refreshes, 'requests' => $requests, 'container_builds' => $events['BuildContainer']['calls'] ?? 0,
            'container_build_ns' => ($events['BuildContainer']['inclusive_ns'] ?? 0) + ($events['Compile']['inclusive_ns'] ?? 0)];
    }
    if (($boots || $layers['database_reset']) && !$m['sql_ops'] && !$requests && !$m['http_ns']
        && !$m['db_without_pdo_tests'] && !$m['spawns'] && !isset($events['Prepare'])) {
        $leads['over_booted_test'] = ['exposed_ns' => $bootTime + $layers['database_reset'], 'boots' => $boots,
            'database_reset_ns' => $layers['database_reset'], 'requests' => 0, 'sql_ops' => 0];
    }
}
