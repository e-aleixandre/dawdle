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
    /** @var array<string, list<array<string, mixed>>> */
    private array $signals = [];
    /** @var array<string, mixed> */
    private array $outside = [];
    private ?string $waitSite = null;
    private int $offset = 0;

    public function __construct(private readonly bool $mixedThresholds = false)
    {
    }

    /** @param array<string, mixed> $report */
    public function append(array $report): void
    {
        $totals = $report['totals'];
        add($this->totals, $totals);
        foreach ($report['files'] as $path => $metrics) {
            $this->files[$path] ??= [];
            add($this->files[$path], $metrics);
        }
        // A global top ten can only contain entries from a local top ten.
        $this->extend($this->slowest, $report['slowest']);
        $this->slowest = ranked($this->slowest, 'wall_ns');
        $this->extend($this->excluded, $report['excluded']);
        $this->excluded = array_slice($this->excluded, 0, MAX_PER_SIGNAL);
        foreach ($report['signals'] as $kind => $entries) {
            $this->signals[$kind] ??= [];
            $this->extend($this->signals[$kind], $entries);
            // Stall ranking uses combined exposure, but eligibility depends on a
            // single operation. A later shard can disqualify the current top ten.
            if (!$this->mixedThresholds || $kind !== 'sql_lock_or_stall') {
                $this->signals[$kind] = ranked($this->signals[$kind]);
            }
        }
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

    /** Sum outside work across processes like case time; keep the slowest wait's site.
     * @param array<string, mixed> $outside
     */
    private function addOutside(array $outside): void
    {
        $site = $outside['max_wait_site'] ?? null;
        unset($outside['max_wait_site']);
        if ($site !== null && $outside['max_wait_ns'] > ($this->outside['max_wait_ns'] ?? 0)) {
            $this->waitSite = $site;
        }
        add($this->outside, $outside);
    }

    /** @param list<array<string, mixed>> $current
     * @param list<array<string, mixed>> $entries
     */
    private function extend(array &$current, array $entries): void
    {
        foreach ($entries as $entry) {
            $entry['case_index'] += $this->offset;
            $current[] = $entry;
        }
    }

    /** @return array<string, mixed> */
    public function summary(float $minNs = 0): array
    {
        if ($this->mixedThresholds) {
            foreach ($this->signals as $kind => $entries) {
                $eligible = array_filter($entries, static fn(array $e): bool => meetsThreshold($kind, $e, $minNs));
                $this->signals[$kind] = ranked(array_values($eligible));
            }
        }
        uasort($this->files, static fn(array $a, array $b): int => $b['wall_ns'] <=> $a['wall_ns']);
        $outside = $this->outside + ($this->waitSite !== null ? ['max_wait_site' => $this->waitSite] : []);
        return ['totals' => $this->totals, 'files' => $this->files, 'signals' => array_filter($this->signals),
            'slowest' => $this->slowest, 'excluded' => $this->excluded] + ($outside ? ['outside' => $outside] : []);
    }
}
