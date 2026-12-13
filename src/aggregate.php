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
    private int $offset = 0;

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
        $this->slowest = ranked($this->combine($this->slowest, $report['slowest']), 'wall_ns');
        $this->excluded = array_slice($this->combine($this->excluded, $report['excluded']), 0, MAX_PER_SIGNAL);
        foreach ($report['signals'] as $kind => $entries) {
            $this->signals[$kind] = ranked($this->combine($this->signals[$kind] ?? [], $entries));
        }
        $this->offset += $totals['tests'] + $totals['invalid_tests'];
    }

    /** @param list<array<string, mixed>> $current
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private function combine(array $current, array $entries): array
    {
        foreach ($entries as $entry) {
            $entry['case_index'] += $this->offset;
            $current[] = $entry;
        }
        return $current;
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        uasort($this->files, static fn(array $a, array $b): int => $b['wall_ns'] <=> $a['wall_ns']);
        return ['totals' => $this->totals, 'files' => $this->files, 'signals' => $this->signals,
            'slowest' => $this->slowest, 'excluded' => $this->excluded];
    }
}
