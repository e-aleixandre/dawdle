<?php

declare(strict_types=1);

namespace Dawdle;

use RuntimeException;

/** @return array<string, string> */
function createSpool(string $dir): array
{
    if (!@mkdir($dir, 0700) || !($stat = stat($dir))) {
        throw new RuntimeException('Cannot create a private trace spool. Check TMPDIR.');
    }
    return ['DAWDLE_SPOOL_DIR' => $dir, 'DAWDLE_SPOOL_ID' => $stat['dev'] . ':' . $stat['ino']];
}

/**
 * @param-out bool $complete Whether the process finished its run.
 * @return array<string, mixed>
 */
function processReport(string $path, ?FixtureSeries $fixtures, ?DatasetSeries $datasets, ?bool &$complete): array
{
    if (is_link($path) || !is_file($path) || !($fp = @fopen($path, 'rb'))) {
        throw new RuntimeException('Unreadable trace.');
    }
    $header = fgets($fp, 16);
    if ($header === false && feof($fp)) {
        // Died before writing the header, or the disk was full: no cases.
        fclose($fp);
        return [];
    }
    if ($header !== "W\t5\n") {
        fclose($fp);
        throw new RuntimeException('Missing or incompatible trace header; rebuild DAWDLE_SO.');
    }
    // A PHPUnit isolation parent may hand off every case.
    $complete = false;
    return readTrace($fp, $complete, allowEmpty: true, fixtures: $fixtures, datasets: $datasets);
}

/**
 * Read only after the runner has exited. A process killed by a CI timeout or
 * the OOM killer leaves a trace without footer: keep the cases it completed
 * and count it, so a partial report never passes for a complete one.
 * @return array<string, mixed>
 */
function readSpool(string $dir, float $minMs, bool $serial, ?string $project = null): array
{
    $names = @scandir($dir);
    if ($names === false) {
        throw new RuntimeException('Cannot read the trace spool.');
    }
    $names = array_values(array_diff($names, ['.', '..']));
    foreach ($names as $name) {
        if (!preg_match('/^\d+-\d+\.trace$/D', $name)) {
            throw new RuntimeException('Unexpected file in the trace spool.');
        }
    }
    // A lone serial process keeps its process-local report and fixture series.
    $single = $serial && count($names) === 1;
    $aggregate = new Aggregate();
    // With one process per isolated case, a fixture can only repeat across traces.
    $fixtures = new FixtureSeries();
    $datasets = new DatasetSeries();
    $workers = $incomplete = 0;
    foreach ($names as $name) {
        $complete = false;
        try {
            $fixtures->beginProcess($aggregate->observedCases());
            $datasets->beginProcess($aggregate->observedCases());
            $report = processReport("$dir/$name", $single ? null : $fixtures, $single ? null : $datasets, $complete);
        } catch (RuntimeException $e) {
            throw new RuntimeException("Invalid trace ($name): " . $e->getMessage(), previous: $e);
        }
        $incomplete += (int) !$complete;
        if ($report) {
            $aggregate->append($report);
            ++$workers;
        }
    }
    if (!$workers) {
        throw new RuntimeException(match (true) {
            $incomplete > 0 => 'The runner stopped before completing a test case.',
            $serial => 'No test cases observed. Check filters and runner startup.',
            default => 'No test cases observed in workers. Check filters, PHP_INI_SCAN_DIR and worker startup.',
        });
    }
    if (!$single) {
        $fixtures->finish($aggregate->findings());
        $datasets->finish($aggregate->findings());
    }
    $scope = $single ? ['scope' => 'TestCase::run in the serial runner process'] : ['workers' => $workers,
        'scope' => 'Sum of TestCase::run times across workers; runner_ns is elapsed time of the outer command'];
    return ['schema' => SCHEMA, 'dawdle_version' => VERSION, 'php' => PHP_VERSION, 'min_ms' => $minMs] + $scope
        + ['partial' => $incomplete > 0, 'incomplete_processes' => $incomplete] + $aggregate->summary($minMs * 1e6, $project);
}

function removeSpool(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (array_diff(@scandir($dir) ?: [], ['.', '..']) as $name) {
        @unlink("$dir/$name");
    }
    @rmdir($dir);
}
