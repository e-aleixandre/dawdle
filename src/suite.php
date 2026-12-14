<?php

declare(strict_types=1);

namespace Dawdle;

/** Signed deltas let a later cleanup cancel earlier growth. Keep one witness per file. */
final class MemorySeries
{
    private const CASE_BYTES = 4 * 1024 * 1024;
    private const FILE_BYTES = 16 * 1024 * 1024;

    /** @var array<string, array<string, mixed>> */
    private array $files = [];

    /** @param array{file:string, method:string, case_index:int} $identity
     * @param array<string, mixed> $m
     * @param array<string, array<string, mixed>> $leads
     */
    public function observe(array $identity, array $m, array &$leads): void
    {
        if ($identity['case_index'] === 1 || isset($m['events']['Compile']) || ($m['events']['Autoload']['calls'] ?? 0) >= 50) {
            return;
        }
        $bytes = $m['mem_retained_bytes'];
        $file = $identity['file'];
        $this->files[$file] ??= ['retained_bytes' => 0, 'peak_mem_bytes' => 0, 'exposed_ns' => 0, 'largest' => 0, 'cases' => 0];
        $series = &$this->files[$file];
        $series['retained_bytes'] += $bytes;
        $series['exposed_ns'] += $m['wall_ns'];
        $series['peak_mem_bytes'] = max($series['peak_mem_bytes'], $m['peak_mem_bytes']);
        ++$series['cases'];
        if ($bytes > $series['largest']) {
            $series['largest'] = $bytes;
            $series['witness'] = $identity;
        }
        if ($bytes >= self::CASE_BYTES) {
            $series['reported'] = true;
            $leads['memory_retention'] = ['file' => $file, 'retained_over' => 'case', 'exposed_ns' => $m['wall_ns'], 'retained_bytes' => $bytes,
                'peak_mem_bytes' => $m['peak_mem_bytes']];
        }
    }

    /** Files whose cases each grew too little to qualify, but together did. The largest contributor is the example. */
    public function finish(Findings $findings): void
    {
        foreach ($this->files as $file => $series) {
            if (!isset($series['reported']) && $series['retained_bytes'] >= self::FILE_BYTES) {
                $identity = $series['witness'];
                $cases = $series['cases'];
                unset($series['witness'], $series['largest'], $series['cases']);
                $findings->observe('memory_retention', ['file' => $file], 'generic', $identity, ['retained_over' => 'file'] + $series, $cases);
            }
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
        if ($m['clipped_tests'] || !$setup || $setup * 10 < $m['wall_ns'] * 7) {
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
    if ($m['clipped_tests']) {
        return;
    }
    if ($scans && !$m['growth_ns'] && ($map = heavyMap($scans)) !== null) {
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
        $leads['kernel_reboot_churn'] = ['exposed_ns' => $bootTime, 'kernel_inits' => $m['kernel_inits'],
            'app_refreshes' => $refreshes, 'requests' => $requests];
    }
    if (($boots || $layers['database_reset']) && !$m['sql_ops'] && !$requests && !$m['http_ns']
        && !$m['db_without_pdo_tests'] && !$m['spawns'] && !isset($events['Prepare'])) {
        $leads['over_booted_test'] = ['exposed_ns' => $bootTime + $layers['database_reset'], 'boots' => $boots,
            'database_reset_ns' => $layers['database_reset'], 'requests' => 0, 'sql_ops' => 0];
    }
}
