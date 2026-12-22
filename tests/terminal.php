<?php

declare(strict_types=1);

require __DIR__ . '/reader.php';

function expect(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

/** A finding whose only example is one test. Times are in ms. */
function finding(string $kind, int $ms, array $fields = []): array
{
    return ['kind' => $kind, 'exposed_ns' => $ms * 1_000_000] + $fields + ['cases' => 1, 'files' => 1, 'advice' => "Advice for $kind.",
        'examples' => [['file' => 'tests/ShopTest.php', 'method' => 'testBuy', 'case_index' => 1, 'exposed_ns' => $ms * 1_000_000]]];
}

/** A layer that no finding explains, spread over $files files. */
function layerHotspot(string $layer, int $ms, int $files = 12): array
{
    return ['kind' => 'hotspot', 'layer' => $layer, 'exposed_ns' => $ms * 1_000_000, 'files' => $files,
        'advice' => Dawdle\NO_CAUSE . 'Start with the top file.',
        'top_files' => [['file' => 'tests/HeavyTest.php', 'layer_ns' => 1_600_000_000, 'tests' => 73]]];
}

/** The summary of a run with 10 s inside its 1,200 tests. */
function summary(array $findings, array $totals = [], array $doc = []): string
{
    ob_start();
    Dawdle\human($doc + ['runner_exit' => 0, 'runner_ns' => 12_000_000_000, 'min_ms' => 10.0, 'partial' => false, 'incomplete_processes' => 0,
        'database_drivers' => ['mysql', 'sqlite'], 'findings' => $findings, 'files' => [], 'excluded' => [],
        'totals' => $totals + ['tests' => 1200, 'invalid_tests' => 0, 'clipped_tests' => 0, 'db_without_pdo_tests' => 0,
            'wall_ns' => 10_000_000_000, 'layers_ns' => ['body' => 2_996_000_000, 'pdo' => 7_000_000_000, 'gc' => 4_000_000, 'twig' => 0]],
        'slowest' => [['file' => 'tests/ShopTest.php', 'method' => 'testBuy', 'case_index' => 1, 'wall_ns' => 999_600_000]]]);
    return (string) ob_get_clean();
}

/** The part of a summary under one heading. */
function section(string $summary, string $heading): string
{
    return explode("\n\n", explode("\n$heading\n", $summary, 2)[1] ?? '')[0];
}

// A located cause: what happens, its weight, the line to open, a test that shows it and the whole advice.
$hashing = finding('password_hashing', 7480, ['scope' => 'app', 'site' => 'app/Schema.php:1569', 'cases' => 1544, 'files' => 306,
    'advice' => 'Observed bcrypt cost 12 in tests (cost 4 is ~256x faster). Use the lowest hashing cost in the test environment.']);
expect(summary([$hashing]) === <<<'TXT'

    Dawdle: 1,200 tests, 10.0 s in tests, 12.0 s in total, exit 0

    START HERE
      Password hashing: 7.5 s, 74.8% of test time
      1,544 tests in 306 files

      Open     app/Schema.php:1569
      Seen in  tests/ShopTest.php::testBuy
      Try      Observed bcrypt cost 12 in tests (cost 4 is ~256x faster). Use the
               lowest hashing cost in the test environment.

    SLOWEST TESTS
       1.0 s  tests/ShopTest.php::testBuy

    WHERE TEST TIME WENT
      SQL 70.0%, code in the test methods 30.0%, garbage collection <0.1%
      Database drivers: mysql, sqlite

    Times can overlap. They show where to look, not how much you will save.

    TXT, 'a clear cause');

// Without a confirmed cause the summary says so, and how little the heaviest file explains.
expect(str_contains(summary([layerHotspot('laravel_app', 4770)]), <<<'TXT'
    START HERE
      Laravel app boots: 4.8 s, 47.7% of test time
      Spread over 12 files

      Cause    No specific cause found.
      Open     tests/HeavyTest.php
               Heaviest file: 1.6 s of the 4.8 s, in 73 tests
      Check    Start with the top file.

    TXT), 'no confirmed cause');
expect(str_contains(summary([layerHotspot('setup', 2000, 1)]), "\n  setUp() code: 2.0 s, 20.0% of test time\n  In 1 file\n"),
    'a method name keeps its case');

// The file to open, by precedence.
$opened = static fn(array $fields): string => summary([finding('sleep', 100, $fields)]);
expect(str_contains($opened(['site' => 'src/A.php:3', 'file' => 'tests/B.php']), "Open     src/A.php:3\n  Seen in  tests/ShopTest.php::testBuy\n"),
    'the call site first');
expect(str_contains($opened(['file' => 'tests/B.php']), "Open     tests/B.php\n  Seen in"), "then the finding's file");
expect(str_contains($opened([]), "Open     tests/ShopTest.php::testBuy\n  Try"), 'then the example, once');
expect(!str_contains($opened(['site' => 'tests/ShopTest.php::testBuy']), 'Seen in'), 'a test located by its own name is not repeated');

// The JSON order decides, and at most three more findings follow in short.
$reads = static fn(int $peak): array => finding('repeated_reads', 2, ['scope' => 'body', 'site' => "src/Repo.php:$peak", 'peak_select_count' => $peak]);
$sleeps = array_map(static fn(int $i): array => finding('sleep', 1000 - $i, ['site' => "src/S$i.php:1"]), range(1, 5));
$shown = summary([layerHotspot('body', 900), ...$sleeps, $reads(9), $reads(104), $reads(105)]);
expect(str_contains(section($shown, 'START HERE'), 'Code in the test methods: 900 ms, 9.0% of test time'), 'the first finding is never reordered');
expect(section($shown, 'THEN') === <<<'TXT'
      10.0%  Tests sleeping (999 ms)
             src/S1.php:1
      10.0%  Tests sleeping (998 ms)
             src/S2.php:1
      10.0%  Tests sleeping (997 ms)
             src/S3.php:1
      <0.1%  Up to 104 identical SELECTs in one test (2 ms)
             src/Repo.php:104
    TXT, 'next findings, and the first of ten or more identical SELECTs');
expect(!str_contains($shown, 'every finding is') && str_contains($shown, "save. 4 more\nfindings in the JSON report (--out FILE)."), 'the rest is counted');
expect(str_contains(summary(array_slice($sleeps, 0, 5)), "1 more\nfinding in the JSON"), 'one more finding');
expect(str_contains(summary([$reads(104), $sleeps[0]]), 'every finding is in the JSON')
    && substr_count(summary([$reads(104), $sleeps[0]]), 'identical SELECTs') === 1, 'short findings point to their advice');

// A finding that ranks on much less than its time says why.
$job = finding('hotspot', 9000, ['layer' => 'bus', 'site' => 'app/Observer.php:30', 'nested_sleep_ns' => 8_000_000_000]);
expect(str_contains(summary([$sleeps[0], $job]), "\n  90.0%  Jobs run inline (9.0 s, overlaps other findings)\n"), 'overlapping time');

// Every kind and layer of the reference table reads as documented.
$doc = (string) file_get_contents(dirname(__DIR__) . '/docs/report.md');
foreach (Dawdle\LAYER_NAMES as $layer => $name) {
    expect(isset(Dawdle\LAYERS[$layer]) && str_contains($doc, "| `$layer` | $name |"), "documented layer name: $layer");
}
$titles = [['dataset_churn'], ['destructive_db_reset', 'setup'], ['destructive_db_reset', 'body'], ['factory_cascade'], ['factory_loop'], ['gc_thrashing'],
    ['growing_managed_set'], ['heavy_identity_map'], ['kernel_reboot_churn'], ['lazy_loading'], ['memory_retention'], ['outbound_http'],
    ['over_booted_test'], ['password_hashing'], ['profiler_in_test'], ['repeated_fixture_world'], ['repeated_reads', 'body'],
    ['repeated_reads', 'request'], ['repeated_reads', 'factory'], ['shared_lifecycle', 'setup'], ['shared_lifecycle', 'teardown'], ['sleep'], ['slow_sql']];
foreach ($titles as $names) {
    [$kind, $scope] = $names + [1 => null];
    $title = Dawdle\findingTitle(['kind' => $kind, 'scope' => $scope ?? '', 'cases' => 7777, 'peak_select_count' => 7777]);
    $row = "| `$kind`" . ($scope !== null ? " (`$scope`)" : '') . ' | ' . str_replace('7,777', 'N', $title) . ' |';
    expect(str_contains($doc, $row), "documented title: $row");
}
expect(Dawdle\findingTitle(['kind' => 'from_the_future']) === 'from_the_future', 'an unknown kind keeps its name');

// Nothing to investigate still answers which test is slowest.
$quiet = summary([]);
expect(str_contains($quiet, "exit 0\n\nNothing above 10 ms stands out.\n\nSLOWEST TESTS\n   1.0 s  tests/ShopTest.php::testBuy\n")
    && !str_contains($quiet, 'START HERE') && !str_contains($quiet, 'overlap'), 'no findings');
expect(str_contains(summary([], [], ['min_ms' => 0.25]), 'Nothing above 0.25 ms stands out.'), 'a fractional threshold');

// Whatever the times leave out comes before the first finding.
$warned = summary([$hashing], ['invalid_tests' => 13, 'excluded_by_reason' => ['fiber' => 1, 'process_isolation' => 12],
    'clipped_tests' => 2, 'clipped_limits' => ['sql_templates' => 2, 'lifecycle_hooks' => 1], 'db_without_pdo_tests' => 20],
    ['partial' => true, 'incomplete_processes' => 1, 'workers' => 30,
        'outside' => ['wall_ns' => 43_900_000_000, 'before_first_ns' => 43_800_000_000, 'max_wait_site' => 'tests/my bootstrap.php:15']]);
expect(explode("\nSTART HERE\n", $warned)[0] === <<<'TXT'

    Dawdle: 1,200 tests, 10.0 s in tests, 12.0 s in total, exit 0
    Test times are added up across 30 processes.
    WARNING: partial report. 1 test process stopped before finishing. Only tests
    completed before then are included.
    WARNING: 13 tests left out of all times and findings:
      1 test: fibers Dawdle cannot follow (over 16 at once, or one suspended
        inside a factory build or flush scan)
      12 tests: separate process; add --process-isolation after the runner
    WARNING: 2 tests went over a counting limit, so some findings may be missing:
      2 tests: repeated SELECTs (over 4,096 distinct SQL statements)
      1 test: shared setUp() and tearDown() code (over 64 hooks)
    WARNING: 20 tests had database activity without PDO or mysqli statements.
    Queries through other drivers are not counted.
    Another 43.9 s ran outside the tests, 43.8 s of it before the first one.
    Longest wait: tests/my bootstrap.php:15

    TXT, 'warnings first');
expect(str_contains(summary([], ['invalid_tests' => 1]), "WARNING: 1 test left out of all times and findings.\n"), 'reasons unknown in old shards');
$none = summary([], ['tests' => 0, 'wall_ns' => 0, 'layers_ns' => [], 'invalid_tests' => 1, 'excluded_by_reason' => ['depth' => 1]]);
expect(str_ends_with($none, "  1 test: more than 2,048 nested observed calls\n"), 'nothing but exclusions');
foreach ([[999_999_999, 100_000_000_000], [1_000_000_000, 10_000_000_000]] as [$outside, $tests]) {
    expect(!str_contains(summary([], ['wall_ns' => $tests], ['outside' => ['wall_ns' => $outside, 'before_first_ns' => 0]]), 'outside the tests'),
        'immaterial work outside the tests');
}

// Prose stays within 80 columns; only paths may pass it, whole and without control codes.
$path = 'tests/' . str_repeat('Deep Folder/', 8) . "Caf\xe9\e[31mTest.php";
$wide = summary([finding('growing_managed_set', 9999, ['file' => $path, 'advice' => str_repeat('Clear the entity manager. ', 20)]),
    finding('growing_managed_set', 9000, ['file' => $path, 'nested_sleep_ns' => 8_000_000_000])]);
$clean = str_replace("\e", '?', $path);
expect(!str_contains($wide, "\e") && substr_count($wide, " $clean\n") === 2, 'paths never wrap');
foreach (explode("\n", $wide) as $line) {
    expect(strlen($line) <= 80 || str_ends_with($line, $clean), "80 columns: $line");
}
echo "OK: terminal summary\n";
