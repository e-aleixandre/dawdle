<?php

declare(strict_types=1);

namespace Dawdle;

use RuntimeException;

/** @return array<string, string> */
function createSpool(string $dir): array
{
    if (!@mkdir($dir, 0700) || !($stat = stat($dir))) {
        throw new RuntimeException('Cannot create a private worker spool. Check TMPDIR.');
    }
    return ['DAWDLE_SPOOL_DIR' => $dir, 'DAWDLE_SPOOL_ID' => $stat['dev'] . ':' . $stat['ino']];
}

/** @return array<string, mixed> */
function workerReport(string $path, float $minMs, FixtureSeries $fixtures): array
{
    if (is_link($path) || !is_file($path) || !($fp = @fopen($path, 'rb'))) {
        throw new RuntimeException('Unreadable worker trace.');
    }
    if (fgets($fp, 16) !== "W\t1\n") {
        fclose($fp);
        throw new RuntimeException('Missing or invalid worker header.');
    }
    // A PHPUnit isolation parent may hand off every case. Still require END.
    return readTrace($fp, $minMs, allowEmpty: true, fixtures: $fixtures);
}

/** Read only after the coordinator has waited for its workers.
 * @return array<string, mixed>
 */
function readSpool(string $dir, float $minMs): array
{
    $names = @scandir($dir);
    if (!$names) {
        throw new RuntimeException('Cannot read the worker spool.');
    }
    $aggregate = new Aggregate();
    // With one process per isolated case, a fixture can only repeat across traces.
    $fixtures = new FixtureSeries();
    $workers = 0;
    foreach (array_diff($names, ['.', '..']) as $name) {
        if (!preg_match('/^\d+-\d+\.trace$/D', $name)) {
            throw new RuntimeException('Unexpected file in worker spool.');
        }
        try {
            $fixtures->beginProcess($aggregate->observedCases());
            $worker = workerReport("$dir/$name", $minMs, $fixtures);
            if ($worker) {
                $aggregate->append($worker);
                ++$workers;
            }
        } catch (RuntimeException $e) {
            throw new RuntimeException("Incomplete worker trace ($name): " . $e->getMessage(), previous: $e);
        }
    }
    if (!$workers) {
        throw new RuntimeException('No test cases observed in workers. Check filters, PHP_INI_SCAN_DIR and worker startup.');
    }
    $summary = $aggregate->summary();
    $fixtures->finish($summary['signals'], $minMs * 1e6);
    if (isset($summary['signals']['repeated_fixture_world'])) {
        $summary['signals']['repeated_fixture_world'] = ranked($summary['signals']['repeated_fixture_world']);
    }
    return ['schema' => SCHEMA, 'php' => PHP_VERSION, 'min_ms' => $minMs, 'workers' => $workers,
        'scope' => 'Sum of TestCase::run times across workers; runner_ns is elapsed time of the outer command']
        + $summary;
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
