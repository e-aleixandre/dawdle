<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/report.php';
require dirname(__DIR__) . '/src/aggregate.php';
require dirname(__DIR__) . '/src/terminal.php';

/** The report of one serial trace, as the CLI builds it. */
function analyze(string $path, float $min = 10.0): array
{
    $aggregate = new Dawdle\Aggregate();
    $aggregate->append(Dawdle\readTrace(fopen($path, 'rb'), $complete));
    return ['schema' => Dawdle\SCHEMA, 'php' => PHP_VERSION, 'min_ms' => $min, 'scope' => 'test',
        'partial' => !$complete, 'incomplete_processes' => (int) !$complete, 'runner_ns' => 30000000, 'runner_exit' => 0]
        + $aggregate->summary($min * 1e6);
}

/** Findings of a kind, in rank order. */
function found(array $report, string $kind): array
{
    return array_values(array_filter($report['findings'], static fn(array $f): bool => $f['kind'] === $kind));
}

const RUNTIME_ROW = "M\t0\t0\t0\t0\t0\t0\t0\t0\t\t\t0\t0\n";
