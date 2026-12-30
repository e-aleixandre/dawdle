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

    Dawdle: 1,200 tests, 10.0 s in tests, 12.0 s in total, runner exit 0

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
$called = finding('password_hashing', 100, ['scope' => 'app']);
$called['examples'][0]['site'] = 'app/Toggle.php:51';
expect(str_contains(summary([$called]), "Open     app/Toggle.php:51\n  Seen in  tests/ShopTest.php::testBuy\n")
    && str_contains(section(summary([$hashing, $called]), 'THEN'), "\n         app/Toggle.php:51"), "the example's call site before its test");
expect(!str_contains($opened(['site' => 'tests/ShopTest.php::testBuy']), 'Seen in'), 'a test located by its own name is not repeated');

// The JSON order decides, and at most five more known causes follow in short.
$reads = static fn(int $peak): array => finding('repeated_reads', 2, ['scope' => 'body', 'site' => "src/Repo.php:$peak", 'peak_select_count' => $peak]);
$sleeps = array_map(static fn(int $i): array => finding('sleep', 1000 - $i, ['site' => "src/S$i.php:1"]), range(1, 7));
$shown = summary([layerHotspot('body', 900), layerHotspot('pdo', 800), ...$sleeps, layerHotspot('gc', 700), $reads(9), $reads(104), $reads(105)]);
expect(str_contains(section($shown, 'START HERE'), 'Code in the test methods: 900 ms, 9.0% of test time'), 'the first finding is never reordered');
expect(section($shown, 'THEN') === <<<'TXT'
      10.0%  Tests sleeping (999 ms)
             src/S1.php:1
      10.0%  Tests sleeping (998 ms)
             src/S2.php:1
      10.0%  Tests sleeping (997 ms)
             src/S3.php:1
      10.0%  Tests sleeping (996 ms)
             src/S4.php:1
       9.9%  Tests sleeping (995 ms)
             src/S5.php:1
      <0.1%  Same SELECT repeated up to 104 times in one test (2 ms, listed for its
             count: a slower database makes it cost more)
             src/Repo.php:104
    TXT, 'next known causes, and the first SELECT repeated ten times or more, with the reason to list it');
expect(str_contains($shown, "Start with the top file.\n\n  Known causes, each with a place to open, are listed next.\n\nTHEN\n")
    && !str_contains(summary($sleeps), 'Known causes') && !str_contains(summary([layerHotspot('body', 900)]), 'Known causes'),
    'a first finding without a cause points to the known ones');
expect(str_contains($shown, "\n  No specific cause found for SQL, garbage collection.\n") && !str_contains(summary($sleeps), 'No specific cause'),
    'other layers without a cause are named, not listed as causes');
expect(!str_contains($shown, 'every finding is') && str_contains($shown, "save. 4 more\nfindings in the JSON report (--out FILE), the largest of 994 ms."),
    'the rest is counted, with the largest one left out');
expect(str_contains(summary([layerHotspot('body', 3000), layerHotspot('pdo', 2000), ...$sleeps]), "save. 2 more\nfindings in the JSON report (--out FILE), the largest of 994 ms."),
    'layers named above are neither counted nor the largest');
$requested = ['advice' => 'Code asks for 89% of this time.'] + layerHotspot('gc', 900);
expect(str_contains($gc = summary([$requested]), "Garbage collection: 900 ms") && str_contains($gc, 'Cause    Code asks for 89%')
    && !str_contains($gc, 'No specific cause') && !str_contains($gc, '  Check '), 'a layer whose advice has a cause');
expect(str_contains(summary($sleeps), "1 more\nfinding in the JSON"), 'one more finding');
expect(str_contains(summary([$reads(104), $sleeps[0]]), 'every finding is in the JSON')
    && substr_count(summary([$reads(104), $sleeps[0]]), 'Same SELECT') === 1, 'short findings point to their advice');

expect(str_contains(summary([...$sleeps, $reads(10)]), 'Same SELECT repeated up to 10 times'), 'ten times are enough');

// A finding that ranks on at most 80% of its time says so, first or not.
$job = static fn(int $sleep): array => finding('hotspot', 1000, ['layer' => 'bus', 'site' => 'app/Observer.php:30', 'nested_sleep_ns' => $sleep]);
expect(str_contains(summary([$sleeps[0], $job(200_000_000)]), "\n  10.0%  Jobs run inline (1.0 s, overlaps other findings)\n")
    && str_contains(summary([$job(200_000_000)]), "\n  Jobs run inline: 1.0 s, 10.0% of test time, overlaps other findings\n"), 'overlapping time');
expect(!str_contains(summary([$job(199_999_999), $job(199_999_999)]), 'overlaps'), 'little overlap');
// A layer overlaps with the findings that explain part of it: 1.4 s of SQL in reads leave 80% of 7 s.
$sql = static fn(int $ms): string => summary([layerHotspot('pdo', 7000), finding('repeated_reads', $ms, ['scope' => 'body', 'peak_select_count' => 6])]);
expect(str_contains($sql(1400), "\n  SQL: 7.0 s, 70.0% of test time, overlaps other findings\n") && !str_contains($sql(1399), 'overlaps'),
    'a layer partly explained by a later finding');

// Factories go by their class, in full only when two on screen would read the same.
$cascade = static fn(string $class): array => finding('factory_cascade', 3200, ['factory' => $class]);
$built = summary([$cascade('App\\PhotoFactory'), $cascade('App\\UserFactory'), $cascade('Shop\\UserFactory')]);
expect(str_contains($built, "\n  Factories building related records: PhotoFactory, 3.2 s, 32.0% of test time\n")
    && str_contains($built, "\n  32.0%  Factories building related records: App\\UserFactory (3.2 s)\n")
    && str_contains($built, "\n  32.0%  Factories building related records: Shop\\UserFactory (3.2 s)\n"), 'factory names');
expect(str_contains(section(summary([$cascade('App\\PhotoFactory'), $cascade('App\\PhotoFactory')]), 'THEN'), ': PhotoFactory ('),
    'one factory in two findings keeps its short name');

// Every kind and layer of the reference table reads as documented.
$doc = (string) file_get_contents(dirname(__DIR__) . '/docs/report.md');
foreach (Dawdle\LAYER_NAMES as $layer => $name) {
    expect(isset(Dawdle\LAYERS[$layer]) && str_contains($doc, "| `$layer` | $name |"), "documented layer name: $layer");
}
$titles = [['dataset_churn'], ['destructive_db_reset', 'setup'], ['destructive_db_reset', 'body'], ['explicit_gc'], ['factory_cascade'], ['factory_loop'], ['gc_thrashing'],
    ['growing_managed_set'], ['heavy_identity_map'], ['kernel_reboot_churn'], ['lazy_loading'], ['memory_retention'], ['outbound_http'],
    ['over_booted_test'], ['password_hashing'], ['profiler_in_test'], ['repeated_fixture_world'], ['repeated_reads', 'body'],
    ['repeated_reads', 'request'], ['repeated_reads', 'factory'], ['shared_lifecycle', 'setup'], ['shared_lifecycle', 'teardown'], ['sleep'], ['slow_sql']];
foreach ($titles as $names) {
    [$kind, $scope] = $names + [1 => null];
    $title = Dawdle\findingTitle(['kind' => $kind, 'scope' => $scope ?? '', 'cases' => 7777, 'peak_select_count' => 7777, 'calls' => 7777,
        'packages' => ['PACKAGE']]);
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

    Dawdle: 1,200 tests, 10.0 s in tests, 12.0 s in total, runner exit 0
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
// At least 1 s, and at least 10% of the time inside and outside the tests.
foreach ([[1_000_000_000, 9_000_000_000, true], [999_999_999, 1_000_000_000, false], [1_000_000_000, 9_000_000_001, false]] as [$outside, $tests, $told]) {
    $shown = summary([], ['wall_ns' => $tests], ['outside' => ['wall_ns' => $outside, 'before_first_ns' => 0]]);
    expect(str_contains($shown, 'outside the tests') === $told, "work outside the tests: $outside of $tests");
}
$slow = array_map(static fn(int $i): array => ['file' => 'tests/SlowTest.php', 'method' => "test$i", 'wall_ns' => (5 - $i) * 1_000_000_000], range(1, 4));
expect(section(summary([], [], ['slowest' => $slow]), 'SLOWEST TESTS') === "   4.0 s  tests/SlowTest.php::test1\n   3.0 s  tests/SlowTest.php::test2\n"
    . '   2.0 s  tests/SlowTest.php::test3', 'the three slowest tests');

// CPU, when the report has it: beside each slow test and for the suite. SQLite computes inside PHP, other databases elsewhere.
$cpu = static fn(int $children, array $drivers): string => summary([], ['cpu_ns' => 2_500_000_000, 'child_cpu_ns' => $children], ['database_drivers' => $drivers,
    'slowest' => [['cpu_ns' => 40_000_000, 'child_cpu_ns' => $children] + $slow[0], $slow[1]]]);
expect(section($cpu(0, ['mysql', 'sqlite']), 'SLOWEST TESTS') === "   4.0 s  tests/SlowTest.php::test1 (PHP CPU 40 ms)\n   3.0 s  tests/SlowTest.php::test2", 'CPU of a slow test');
expect(str_contains($cpu(0, ['mysql', 'sqlite']), "\n  PHP used 2.5 s of CPU in 10.0 s of test time; the database server's CPU is not\n  visible.\n"), 'CPU of the suite');
expect(str_contains($cpu(1_200_000_000, ['sqlite']), "\n  PHP used 2.5 s of CPU in 10.0 s of test time, and its child processes 1.2 s.\n")
    && str_contains($cpu(1_200_000_000, []), 'test1 (PHP CPU 40 ms, child processes 1.2 s)'), 'CPU of child processes');

// Prose stays within 80 columns; only paths may pass it, whole.
$path = 'tests/' . str_repeat('Deep Folder/', 8) . "Caf\xe9\e[31mTest.php";
$wide = summary([finding('growing_managed_set', 9999, ['file' => $path, 'advice' => str_repeat('Clear the entity manager. ', 20)]),
    finding('growing_managed_set', 9000, ['file' => $path, 'nested_sleep_ns' => 8_000_000_000])]);
$clean = str_replace(["\e", "\xe9"], '?', $path);
expect(substr_count($wide, " $clean\n") === 2, 'paths never wrap');
foreach (explode("\n", $wide) as $line) {
    expect(strlen($line) <= 80 || str_ends_with($line, $clean), "80 columns: $line");
}

// Text from a report is data: valid UTF-8 stays, control codes and broken bytes never reach the terminal.
$texts = ['Ñandú 日本 😀' => 'Ñandú 日本 😀', "a\e[31m\r\n\tb\x7f" => 'a?[31m???b?', "a\u{85}b\u{9b}" => 'a?b?', "Caf\xe9.json" => 'Caf?.json',
    "\xc3" => '?', "\xc0\xaf" => '??', "\xed\xa0\x80" => '???', "\xf4\x90\x80\x80" => '????', "\xe2\x82x" => '??x'];
foreach ($texts as $raw => $label) {
    expect(Dawdle\reportLabel($raw) === $label, 'label: ' . bin2hex($raw));
}
$bad = "é\e\u{9b}\xe9";
$place = static fn(array $fields): array => finding('sleep', 100, ['advice' => "advice$bad"] + $fields);
$example = $place([]);
$example['examples'][0] = ['file' => "file$bad", 'method' => "method$bad", 'site' => "called$bad"] + $example['examples'][0];
$heavy = layerHotspot("layer$bad", 100);
$heavy['top_files'][0]['file'] = "heavy$bad";
$doc = ['database_drivers' => ["driver$bad"], 'slowest' => [['file' => "slow$bad", 'method' => "test$bad", 'wall_ns' => 1]],
    'outside' => ['wall_ns' => 10_000_000_000, 'before_first_ns' => 0, 'max_wait_site' => "wait$bad"]];
$shown = summary([$example, $place(['site' => "site$bad"]), $place(['file' => "path$bad"]), $heavy],
    ['clipped_tests' => 1, 'clipped_limits' => ["limit$bad" => 1], 'layers_ns' => ["time$bad" => 1]], $doc)
    . summary([$heavy, ['kind' => "kind$bad"] + $cascade("App\\Factory$bad")]);
foreach (['advice', 'file', 'method', 'called', 'layer', 'heavy', 'driver', 'slow', 'test', 'wait', 'site', 'path', 'limit', 'time', 'kind', 'Factory'] as $text) {
    expect(str_contains(strtolower($shown), strtolower($text) . 'é???'), "clean $text");
}
expect(!str_contains($shown, "\e") && preg_match('//u', $shown) === 1, 'the whole summary is clean');
echo "OK: terminal summary\n";
