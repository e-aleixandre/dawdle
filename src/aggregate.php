<?php

declare(strict_types=1);

namespace Dawdle;

/** Combine complete reports, never interleave traces or join process-local series. */
final class Aggregate
{
    /** @var array<string, mixed> */
    private array $totals = [];
    /** @var array<string, array<string, mixed>> */
    private array $files = [];
    /** @var list<array<string, mixed>> */
    private array $slowest = [];
    /** @var list<array<string, mixed>> */
    private array $excluded = [];
    /** @var array<string, mixed> */
    private array $outside = [];
    /** @var array<string, mixed> Site and packages of the slowest outside wait. */
    private array $wait = [];
    /** @var array<string, true> */
    private array $drivers = [];
    private readonly Findings $findings;
    private int $offset = 0;
    /** Test processes behind the cases, summed over shards. */
    private int $processes = 0;
    /** Every report counted its excluded cases by reason; shards from older versions did not. */
    private bool $reasons = true;
    private bool $profilerCoverage = true;
    /** Every report with cases measured CPU: a partial sum would pass for the whole one. */
    private bool $cpuCoverage = true;

    public function __construct()
    {
        $this->findings = new Findings();
    }

    /** @param array<string, mixed> $report Read from a trace or a shard, with its findings not yet ranked. */
    public function append(array $report): void
    {
        $totals = $report['totals'];
        add($this->totals, $totals);
        $this->reasons = $this->reasons && array_sum($totals['excluded_by_reason'] ?? []) === $totals['invalid_tests'];
        if ($totals['tests'] && !isset($totals['symfony_profiler_cases'])) {
            $this->profilerCoverage = false;
        }
        $this->cpuCoverage = $this->cpuCoverage && (!$totals['tests'] || isset($totals['cpu_ns']));
        $this->drivers += array_fill_keys($report['database_drivers'] ?? [], true);
        $this->processes += $report['processes'] ?? 1;
        foreach ($report['files'] as $path => $metrics) {
            $this->files[$path] ??= [];
            add($this->files[$path], $metrics);
        }
        // A global top ten can only contain entries from a local top ten.
        $this->slowest = ranked([...$this->slowest, ...$this->shift($report['slowest'])], 'wall_ns');
        $this->excluded = array_slice([...$this->excluded, ...$this->shift($report['excluded'])], 0, MAX_LISTED);
        $this->findings->absorb($report['findings'], $this->offset);
        if (isset($report['outside'])) {
            $this->addOutside($report['outside']);
        }
        $this->offset += $totals['tests'] + $totals['invalid_tests'];
    }

    /** Cases appended so far, valid or excluded: the next report's index offset. */
    public function observedCases(): int
    {
        return $this->offset;
    }

    /** For patterns shared by several processes, finished after the last one. */
    public function findings(): Findings
    {
        return $this->findings;
    }

    /** Sum outside work across processes like case time; keep the slowest wait's location.
     * @param array<string, mixed> $outside
     */
    private function addOutside(array $outside): void
    {
        $wait = array_intersect_key($outside, ['max_wait_site' => 1, 'max_wait_packages' => 1]);
        $outside = array_diff_key($outside, $wait);
        if ($outside['max_wait_ns'] > ($this->outside['max_wait_ns'] ?? 0)) {
            $this->wait = $wait;
        }
        add($this->outside, $outside);
    }

    /** @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function shift(array $entries): array
    {
        foreach ($entries as &$entry) {
            $entry['case_index'] += $this->offset;
        }
        return $entries;
    }

    /** Both levels of the report. The suite totals, the time outside cases, the
     * excluded cases and the findings come first and the per-file metrics last,
     * so a reader that stops early still has the summary and what it leaves out.
     * @param ?string $project The profiled project's directory; null in a merge.
     * @return array<string, mixed>
     */
    public function summary(float $minNs, ?string $project = null): array
    {
        uasort($this->files, static fn(array $a, array $b): int => $b['wall_ns'] <=> $a['wall_ns']);
        $outside = $this->outside ? ['outside' => $this->outside + $this->wait] : [];
        $totals = $this->totals;
        if (isset($totals['excluded_by_reason'])) {
            ksort($totals['excluded_by_reason']);
        }
        // A partial count by reason would pass for the whole one.
        if (!$this->reasons) {
            unset($totals['excluded_by_reason']);
        }
        // Old shards may have omitted findings below their threshold. Never infer coverage from them.
        if (!$this->profilerCoverage) {
            unset($totals['symfony_profiler_cases']);
        }
        if (!$this->cpuCoverage) {
            $cpu = array_flip(CPU_METRICS);
            $totals = array_diff_key($totals, $cpu);
            $this->files = array_map(static fn(array $file): array => array_diff_key($file, $cpu), $this->files);
        }
        $drivers = array_keys($this->drivers);
        sort($drivers);
        return ['frameworks' => frameworks($this->totals['events'] ?? [], $this->outside['events'] ?? []),
            'database_drivers' => $drivers, 'totals' => $totals] + $outside + ['excluded' => $this->excluded,
            'findings' => $this->findings->report($minNs, $totals, $this->files, $project, $this->processes),
            'slowest' => $this->slowest, 'files' => $this->files];
    }
}
