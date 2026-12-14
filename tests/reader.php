<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/report.php';

function analyze(string $path, float $min = 10.0): array
{
    $report = Dawdle\readTrace(fopen($path, 'rb'), $min, $ended);
    return $report + ['partial' => !$ended, 'incomplete_processes' => (int) !$ended, 'runner_ns' => 30000000, 'runner_exit' => 0];
}

const RUNTIME_ROW = "M\t0\t0\t0\t0\t0\t0\t0\t0\t\n";
