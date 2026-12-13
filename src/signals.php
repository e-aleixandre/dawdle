<?php

declare(strict_types=1);

namespace Dawdle;

/** @param array<string, mixed> $entry */
function tip(string $kind, array $entry): string
{
    if ($kind === 'sleep' && $entry['pattern'] === 'polling') {
        return 'Possible synchronization. Check the wait condition or use notification; do not freeze the clock.';
    }
    return TIPS[$kind] ?? '';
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
    foreach (['RefreshDatabase', 'DatabaseMigrations', 'DatabaseTransactions', 'MigrateFresh', 'Migrate', 'Rollback'] as $e) {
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

/** @param array<string, list<array<string, mixed>>> $signals
 * @param array<string, mixed> $entry
 */
function recordSignal(array &$signals, string $kind, array $entry, float $minNs): void
{
    if ($entry['exposed_ns'] <= 0 || $entry['exposed_ns'] < $minNs) {
        return;
    }
    if (($entry['first_site'] ?? null) === '') {
        unset($entry['first_site']);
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
                $polling = $m['sleeps'] >= 3 || $context['interleaved'] || isset($groups['Wait']) || isset($groups['Poll']) || $m['spawns'];
                $entry += ['pattern' => $polling ? 'polling' : 'fixed', 'calls' => $m['sleeps'],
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
        $leads[$kind] = $entry;
    }
    foreach ($leads as $kind => $entry) {
        recordSignal($signals, $kind, $identity + $entry, $minNs);
    }
}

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
    public function observe(array $identity, array $m, array &$leads, float $minNs): void
    {
        if ($identity['case_index'] === 1 || isset($m['events']['Compile'])) {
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
        if ($bytes >= self::CASE_BYTES && $m['wall_ns'] >= $minNs) {
            $series['reported'] = true;
            $leads['memory_retention'] = ['scope' => 'case', 'exposed_ns' => $m['wall_ns'], 'retained_bytes' => $bytes,
                'peak_mem_bytes' => $m['peak_mem_bytes']];
        }
    }

    /** @param array<string, list<array<string, mixed>>> $signals */
    public function finish(array &$signals, float $minNs): void
    {
        foreach ($this->files as $series) {
            if (!isset($series['reported']) && $series['retained_bytes'] >= self::FILE_BYTES) {
                $identity = $series['witness'];
                unset($series['witness'], $series['largest']);
                recordSignal($signals, 'memory_retention', $identity + ['scope' => 'file'] + $series, $minNs);
            }
        }
    }
}
