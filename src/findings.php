<?php

declare(strict_types=1);

namespace Dawdle;

require_once __DIR__ . '/advice.php';

/** Fields that locate a finding. Together with its kind, they identify it across reports. */
const LOCATION = ['layer', 'pattern', 'scope', 'site', 'packages', 'file', 'factory', 'collectors'];

/** Example evidence summed or maximized into the finding itself. */
const FINDING_SUMS = ['calls', 'retry_sleep_ns', 'nested_sleep_ns', 'nested_scan_ns', 'nested_hash_ns', 'nested_reset_ns', 'explicit_gc_ns', 'stalled_ops', 'processes',
    'ddl_ops', 'truncate_ops', 'phase_ns', 'unused_db_cases', 'wall_ns', 'body_sql_ops', 'body_requests', 'body_other_cases',
    'database_reset_ns', 'container_builds', 'container_build_ns', 'polling_cases'];
const FINDING_PEAKS = ['peak_select_count', 'max_sql_op_ns', 'max_sleep_ns', 'spawns_in_case', 'max_cost', 'max_time_cost', 'max_builds'];

/** Packages of the framework password hashers: their cost is configured once for the suite, not where they are called. */
const FRAMEWORK_HASHERS = ['laravel/framework', 'illuminate/hashing', 'symfony/password-hasher'];

/**
 * The part of a location that identifies a finding, and the rest, which its
 * examples keep. Password hashing through a framework's hasher is one setting
 * for the whole suite, so its call sites only tell the examples apart; a direct
 * password_hash() call is fixed at its own site. Likewise, a library that asks
 * for garbage collection decides it for every line that reaches it.
 * @param array<string, mixed> $where
 * @return array{array<string, mixed>, array<string, mixed>}
 */
function findingLocation(string $kind, array $where): array
{
    if ($kind === 'explicit_gc' && isset($where['packages'])) {
        return [['packages' => array_slice($where['packages'], 0, 1)], array_intersect_key($where, ['site' => true])];
    }
    if ($kind !== 'password_hashing' || !array_intersect(FRAMEWORK_HASHERS, $where['packages'] ?? [])) {
        return [$where, []];
    }
    return [array_diff_key($where, ['site' => true, 'packages' => true]), array_intersect_key($where, ['site' => true])];
}

/** Example cases kept per finding. */
const FINDING_EXAMPLES = 3;

/** Identical SELECTs in one scope that are reported whatever their time: N+1 queries are cheap on a local database. */
const REPEATED_READ_COUNT = 10;

/** Findings that a count qualifies on its own: they are reported whatever their time.
 * @param array<string, mixed> $g
 */
function counted(array $g): bool
{
    return $g['kind'] === 'repeated_reads' && ($g['peak_select_count'] ?? 0) >= REPEATED_READ_COUNT;
}

/** Files whose cases must share a lifecycle hook or a child factory for it to be a finding: one file's is that file's own. */
const SHARED_FILES = 2;

/** @param array<string, mixed> $g A finding with its file count. */
function shared(array $g): bool
{
    $spread = $g['kind'] === 'shared_lifecycle' || ($g['kind'] === 'factory_cascade' && ($g['scope'] ?? null) === 'child');
    return !$spread || $g['files'] >= SHARED_FILES;
}

/** A layer is a hotspot from this share of case time, unless findings already explain half of it. */
const HOTSPOT_SHARE = .10;

/**
 * Suite-level findings: one group per kind and location, summed over every
 * case that contributed, whatever the case's own exposure. Groups are only
 * filtered and ranked in report(), so worker traces and CI shards can be
 * combined before deciding what matters.
 */
final class Findings
{
    /** @var array<string, array<string, mixed>> */
    private array $groups = [];

    /**
     * @param array<string, mixed> $where Location fields (see LOCATION); empty values are dropped.
     * @param array{file:string, method:string, case_index:int} $identity
     * @param array<string, mixed> $evidence exposed_ns plus kind-specific counts for the example.
     * @param int $cases Cases this observation stands for: several for a pattern shared by cases.
     */
    public function observe(string $kind, array $where, string $framework, array $identity, array $evidence, int $cases = 1): void
    {
        [$where, $example] = findingLocation($kind, array_filter($where, static fn($v): bool => $v !== '' && $v !== []));
        $group = &$this->group($kind, $where, $framework);
        $group['cases'] += $cases;
        $group['file_set'][$identity['file']] = true;
        $this->add($group, $identity + $evidence, [$identity + $evidence + $example]);
    }

    /** Adds the findings of another trace, offsetting its case indices. */
    public function absorb(self $other, int $offset): void
    {
        foreach ($other->groups as $theirs) {
            $group = &$this->group($theirs['kind'], array_intersect_key($theirs, array_flip(LOCATION)), $theirs['framework']);
            $group['cases'] += $theirs['cases'];
            $group['file_set'] += $theirs['file_set'];
            $group['other_files'] += $theirs['other_files'];
            $this->add($group, $theirs, self::shift($theirs['examples'], $offset));
        }
    }

    /**
     * Adds located findings exported by a report.
     * @param list<array<string, mixed>> $findings
     */
    public function import(array $findings, int $offset): void
    {
        foreach ($findings as $f) {
            // A report before 0.7.0 located framework hashing at its call sites: its examples take the site.
            [$where, $example] = findingLocation($f['kind'], array_intersect_key($f, array_flip(LOCATION)));
            $group = &$this->group($f['kind'], $where, $f['framework']);
            $group['cases'] += $f['cases'];
            // Without the file names, a file seen by two reports counts twice.
            $group['other_files'] += $f['files'];
            $examples = array_values(array_map(static fn(array $e): array => $e + $example, $f['examples']));
            $this->add($group, $f, self::shift($examples, $offset));
        }
    }

    /**
     * Findings at or above the suite-wide threshold, plus hotspots on layers
     * that no finding explains, ranked by the time each adds to the others.
     * @param array<string, mixed> $totals
     * @param array<string, array<string, mixed>> $files
     * @param ?string $project The profiled project's directory, whose installed packages advice can check; null in a merge.
     * @param int $processes Test processes that ran the cases.
     * @return list<array<string, mixed>>
     */
    public function report(float $minNs, array $totals, array $files, ?string $project = null, int $processes = 1): array
    {
        $found = [];
        $factoryHashing = false;
        foreach ($this->groups as $g) {
            $g['files'] = count($g['file_set']) + $g['other_files'];
            unset($g['file_set'], $g['other_files']);
            if ($g['exposed_ns'] > 0 && ($g['exposed_ns'] >= $minNs || counted($g)) && shared($g)) {
                $found[] = $g;
                if ($g['kind'] === 'password_hashing' && $g['scope'] === 'factory') {
                    $factoryHashing = true;
                }
            }
        }
        // Collections whose callers are below the threshold or unknown have no finding of their own to explain them.
        $callers = array_filter($found, static fn(array $f): bool => $f['kind'] === 'explicit_gc');
        $unexplained = max(0, ($totals['explicit_gc_ns'] ?? 0) - array_sum(array_column($callers, 'exposed_ns')));
        foreach ($found as &$f) {
            if (isset($f['explicit_gc_ns'])) {
                $f['nested_explicit_gc_ns'] = max(0, $f['explicit_gc_ns'] - $unexplained);
            }
        }
        unset($f);
        $explained = explained($found, $totals['layers_ns'], $files);
        $found = [...$found, ...hotspots($totals, $files, $explained, $minNs)];
        usort($found, static fn(array $a, array $b): int
            => [weight($b, $explained), $b['cases'] ?? 0] <=> [weight($a, $explained), $a['cases'] ?? 0]);
        foreach ($found as &$f) {
            $f['advice'] = advice($f, $totals['events'] ?? [], $project, $totals['tests'] ?? 0, $processes,
                $totals['symfony_profiler_cases'] ?? null);
            if ($factoryHashing && $f['kind'] === 'factory_loop' && !empty($files[$f['file']]['factory_hash_ns'])) {
                $f['advice'] .= FACTORY_HASH_HINT;
            }
        }
        unset($f);
        return array_map(order(...), $found);
    }

    /**
     * @param array<string, mixed> $where
     * @return array<string, mixed>
     */
    private function &group(string $kind, array $where, string $framework): array
    {
        // The same location must make the same key, whatever order its fields came in.
        $where = keysInOrder($where, LOCATION);
        $key = json_encode([$kind, $where], JSON_THROW_ON_ERROR);
        $this->groups[$key] ??= ['kind' => $kind] + $where + ['framework' => $framework, 'exposed_ns' => 0, 'cases' => 0,
            'file_set' => [], 'other_files' => 0, 'examples' => []];
        $group = &$this->groups[$key];
        if ($group['framework'] === 'generic') {
            $group['framework'] = $framework;
        }
        return $group;
    }

    /**
     * @param array<string, mixed> $group
     * @param array<string, mixed> $evidence Summed into the group.
     * @param list<array<string, mixed>> $examples
     */
    private function add(array &$group, array $evidence, array $examples): void
    {
        $group['exposed_ns'] += $evidence['exposed_ns'];
        foreach (FINDING_SUMS as $k) {
            if (isset($evidence[$k])) {
                $group[$k] = ($group[$k] ?? 0) + $evidence[$k];
            }
        }
        foreach (FINDING_PEAKS as $k) {
            if (isset($evidence[$k])) {
                $group[$k] = max($group[$k] ?? 0, $evidence[$k]);
            }
        }
        if (!empty($evidence['has_subprocesses'])) {
            $group['has_subprocesses'] = true;
        }
        $kept = $group['examples'];
        // An example keeps its own file, and the location its finding does not name.
        $shared = array_diff_key(array_intersect_key($group, array_flip(LOCATION)), ['file' => true]);
        foreach ($examples as $e) {
            $kept[] = array_diff_key($e, $shared);
        }
        $group['examples'] = ranked($kept, 'exposed_ns', FINDING_EXAMPLES);
    }

    /**
     * @param list<array<string, mixed>> $examples
     * @return list<array<string, mixed>>
     */
    private static function shift(array $examples, int $offset): array
    {
        foreach ($examples as &$e) {
            $e['case_index'] += $offset;
        }
        return $examples;
    }
}

/** Identity, location and weight first; advice and examples last.
 * @param array<string, mixed> $f
 * @return array<string, mixed>
 */
function order(array $f): array
{
    $last = ['framework', 'advice', 'top_files', 'examples'];
    $first = keysInOrder($f, ['kind', ...LOCATION, 'exposed_ns', 'cases', 'files']);
    return $first + array_diff_key($f, array_flip($last)) + keysInOrder($f, $last);
}

/** The given keys of an array, in the given order.
 * @param array<string, mixed> $values
 * @param list<string> $keys
 * @return array<string, mixed>
 */
function keysInOrder(array $values, array $keys): array
{
    $picked = [];
    foreach ($keys as $key) {
        if (array_key_exists($key, $values)) {
            $picked[$key] = $values[$key];
        }
    }
    return $picked;
}

/**
 * The time of each layer that located findings account for. A finding counts
 * its own time, shared among its layers by their time in the finding's file,
 * or in the suite: findings do not record how their time splits over several
 * layers. Findings can overlap, so no layer is explained beyond its own time.
 * @param list<array<string, mixed>> $found
 * @param array<string, int> $layers Exclusive time per layer in the suite.
 * @param array<string, array<string, mixed>> $files
 * @return array<string, int>
 */
function explained(array $found, array $layers, array $files = []): array
{
    $explained = [];
    foreach ($found as $f) {
        // A shared child's builds are nested factory time, which a root cascade, when the case has one, already explains.
        if ($f['kind'] === 'factory_cascade' && ($f['scope'] ?? null) === 'child') {
            continue;
        }
        // Wrapper time of a method's rows is the boot, reset and hook layers' own, which their findings and hotspots already explain.
        if ($f['kind'] === 'dataset_churn') {
            continue;
        }
        // A lifecycle hook measures the time of its own code, which is in the layer its scope names.
        $hook = $f['kind'] === 'shared_lifecycle';
        $own = array_flip(isset($f['layer']) ? [$f['layer']] : ($hook ? [$f['scope']] : FINDING_LAYERS[$f['kind']] ?? []));
        $where = array_intersect_key($files[$f['file'] ?? '']['layers_ns'] ?? $layers, $own);
        $times = array_filter($where, static fn(int $ns): bool => $ns > 0);
        $total = array_sum($times);
        $time = max(0, $hook ? $f['phase_ns'] ?? 0 : ownTime($f));
        foreach ($times as $layer => $ns) {
            $explained[$layer] = min($layers[$layer] ?? 0, ($explained[$layer] ?? 0) + (int) round($time * ($ns / $total)));
        }
    }
    return $explained;
}

/**
 * A located finding's time without the sleep, Doctrine flush scans, password
 * hashing, manual schema resets and requested garbage collections inside it,
 * which the sleep, managed-set, hashing, destructive_db_reset and explicit_gc
 * findings or layers report.
 * @param array<string, mixed> $f
 */
function ownTime(array $f): int
{
    return $f['exposed_ns'] - ($f['nested_sleep_ns'] ?? 0) - ($f['nested_scan_ns'] ?? 0) - ($f['nested_hash_ns'] ?? 0)
        - ($f['nested_reset_ns'] ?? 0) - ($f['nested_explicit_gc_ns'] ?? 0);
}

/**
 * The time a finding adds to the others, which decides its rank: a layer
 * hotspot only weighs what no finding explains, and a located finding its own time.
 * @param array<string, mixed> $f
 * @param array<string, int> $explained
 */
function weight(array $f, array $explained): int
{
    return isset($f['top_files']) ? $f['exposed_ns'] - ($explained[$f['layer']] ?? 0) : ownTime($f);
}

/**
 * A layer holding a material share of case time without a finding that
 * accounts for at least half of it. Names where the time is, not why.
 * @param array<string, mixed> $totals
 * @param array<string, array<string, mixed>> $files
 * @param array<string, int> $explained
 * @return list<array<string, mixed>>
 */
function hotspots(array $totals, array $files, array $explained, float $minNs): array
{
    $hotspots = [];
    foreach ($totals['layers_ns'] as $layer => $ns) {
        if ($ns <= 0 || $ns < $minNs || $ns < HOTSPOT_SHARE * $totals['wall_ns'] || 2 * ($explained[$layer] ?? 0) >= $ns) {
            continue;
        }
        $spread = [];
        foreach ($files as $path => $file) {
            if ($file['layers_ns'][$layer] ?? 0) {
                $spread[] = ['file' => $path, 'layer_ns' => $file['layers_ns'][$layer], 'tests' => $file['tests']];
            }
        }
        $hotspots[] = ['kind' => 'hotspot', 'layer' => $layer, 'exposed_ns' => $ns, 'files' => count($spread),
            'framework' => 'generic', 'top_files' => ranked($spread, 'layer_ns', FINDING_EXAMPLES)]
            + ($layer === 'gc' && isset($totals['explicit_gc_ns']) ? ['explicit_gc_ns' => $totals['explicit_gc_ns']] : []);
    }
    return $hotspots;
}

/** Frameworks and libraries whose hooks fired anywhere in the run.
 * @param array<string, mixed> ...$events
 * @return list<string>
 */
function frameworks(array ...$events): array
{
    $seen = array_merge(...array_map('array_keys', $events));
    $found = [];
    foreach (FRAMEWORK_EVENTS as $name => $markers) {
        if (array_intersect($markers, $seen)) {
            $found[] = $name;
        }
    }
    return $found;
}
