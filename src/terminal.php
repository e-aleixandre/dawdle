<?php

declare(strict_types=1);

namespace Dawdle;

/**
 * Terminal summary of a dawdle/2 report: one problem to start with, then the
 * rest in less detail. It only reads the report, and prints plain text.
 */

/** Prose wraps here. Paths never wrap, so they can be copied or clicked. */
const TERMINAL_WIDTH = 80;

/** How src/advice.php starts the advice of a layer that no finding explains; it gets its own row here. */
const NO_CAUSE = 'No specific cause found. ';

/** Known causes listed after the first finding. */
const NEXT_FINDINGS = 5;

/** Outside work below this is never summarized in the terminal. */
const OUTSIDE_MATERIAL_NS = 1_000_000_000;

/** Readable layer names; the others already read well. docs/report.md lists them beside the JSON names. */
const LAYER_NAMES = [
    'managed' => 'Doctrine change tracking', 'scan_other' => 'Doctrine change tracking (other)', 'recompute' => 'Doctrine change sets',
    'orm' => 'Doctrine ORM', 'pdo' => 'SQL', 'dbal' => 'Doctrine DBAL', 'profiler' => 'debug collection',
    'kernel' => 'Symfony kernel boots', 'foundry' => 'Foundry factories', 'alice' => 'Alice fixtures',
    'data_fixtures' => 'Doctrine fixtures', 'fixture_convention' => 'fixture code', 'process' => 'child processes',
    'gc' => 'garbage collection', 'hasher' => 'password hashing', 'twig' => 'Twig templates',
    'framework' => 'Symfony serializer, validator and messenger', 'laravel_app' => 'Laravel app boots',
    'database_reset' => 'database resets', 'eloquent' => 'Eloquent', 'connection' => 'Laravel database layer',
    'factory' => 'Laravel factories', 'cake_orm' => 'CakePHP ORM', 'cake_db' => 'CakePHP database layer',
    'cake_fixtures' => 'CakePHP fixtures', 'autoload' => 'class loading', 'setup' => 'setUp() code',
    'body' => 'code in the test methods', 'teardown' => 'tearDown() code', 'request' => 'requests to the app',
    'http_client' => 'HTTP client code', 'other' => 'other code', 'outbound_http' => 'outbound HTTP', 'redis' => 'Redis',
    'crypto_kdf' => 'key generation', 'mailer' => 'sending mail', 'blade' => 'Blade views', 'bus' => 'jobs run inline',
    'filesystem_scan' => 'directory scans',
];

/** @param array<string, mixed> $doc */
function human(array $doc): void
{
    $totals = $doc['totals'];
    printf("\nDawdle: %s, %s in tests, %s in total, runner exit %d\n", quantity($totals['tests'], 'test'),
        duration($totals['wall_ns']), duration($doc['runner_ns']), $doc['runner_exit']);
    if (isset($doc['workers'])) {
        printf("Test times are added up across %s.\n", quantity($doc['workers'], 'process', 'processes'));
    }
    humanNotes($doc);
    humanFindings($doc);
}

/** What the times leave out, before anything is read from them.
 * @param array<string, mixed> $doc A report or a merged report.
 */
function humanNotes(array $doc): void
{
    $totals = $doc['totals'];
    if ($doc['partial']) {
        printParagraph(sprintf('WARNING: partial report. %s stopped before finishing. Only tests completed before then are included.',
            quantity($doc['incomplete_processes'], 'test process', 'test processes')));
    }
    if ($totals['invalid_tests']) {
        humanExcluded($totals);
    }
    if ($totals['clipped_tests']) {
        humanClipped($totals);
    }
    if ($totals['db_without_pdo_tests'] ?? 0) {
        printParagraph(sprintf('WARNING: %s had database activity without PDO or mysqli statements. Queries through other drivers are not counted.',
            quantity($totals['db_without_pdo_tests'], 'test')));
    }
    if (isset($doc['outside'])) {
        humanOutside($doc['outside'], $totals['wall_ns']);
    }
}

/** @param array<string, mixed> $totals */
function humanExcluded(array $totals): void
{
    $lines = [];
    foreach ($totals['excluded_by_reason'] ?? [] as $reason => $tests) {
        $lines[] = quantity($tests, 'test') . ': ' . match ($reason) {
            'process_isolation' => 'separate process; add --process-isolation after the runner',
            'fiber' => 'fibers Dawdle cannot follow (over 16 at once, or one suspended inside a factory build or flush scan)',
            'depth' => 'more than 2,048 nested observed calls',
            'aborted' => 'exit() or a fatal error ended the process inside the test',
            default => 'unbalanced call stack',
        };
    }
    printWarningList(quantity($totals['invalid_tests'], 'test') . ' left out of all times and findings', $lines);
}

/** Each bounded table feeds its own findings: name what went over and what is missing.
 * @param array<string, mixed> $totals
 */
function humanClipped(array $totals): void
{
    $lines = [];
    foreach ($totals['clipped_limits'] ?? [] as $limit => $tests) {
        $lines[] = quantity($tests, 'test') . ': ' . match ($limit) {
            'sql_templates' => 'repeated SELECTs (over 4,096 distinct SQL statements)',
            'managed_scans' => 'Doctrine flushes scanning many entities (over 32,768 scans or 262,144 object handles)',
            'factory_classes' => 'factories building related records (over 64 factory classes or a class name over 255 bytes)',
            'gc_callers' => 'who asked for garbage collection (over 32 callers)',
            'lifecycle_hooks' => 'shared setUp() and tearDown() code (over 64 hooks)',
            default => "some findings ($limit)",
        };
    }
    printWarningList(quantity($totals['clipped_tests'], 'test') . ' went over a counting limit, so some findings may be missing', $lines);
}

/** Show work outside the tests only when it is a material share of the observed time.
 * @param array<string, mixed> $outside
 */
function humanOutside(array $outside, int $testTime): void
{
    $wall = $outside['wall_ns'];
    if ($wall < OUTSIDE_MATERIAL_NS || 10 * $wall < $wall + $testTime) {
        return;
    }
    printParagraph(sprintf('Another %s ran outside the tests, %s of it before the first one.', duration($wall),
        duration($outside['before_first_ns'])));
    if (isset($outside['max_wait_site'])) {
        echo 'Longest wait: ', reportLabel($outside['max_wait_site']), "\n";
    }
}

/** The first finding in full, the next ones in short, and where the time went.
 * @param array<string, mixed> $doc A report or a merged report.
 */
function humanFindings(array $doc): void
{
    $totals = $doc['totals'];
    if (!$totals['tests']) {
        return;
    }
    /** @var list<array<string, mixed>> $findings */
    $findings = $doc['findings'];
    $next = nextFindings($findings);
    if ($findings) {
        $located = array_values(array_filter($findings, static fn(array $f): bool => !isset($f['top_files'])));
        $explained = explained($located, $totals['layers_ns'], $doc['files']);
        $factories = factoryNames([$findings[0], ...$next]);
        humanFirst($findings[0], $totals['wall_ns'], $explained, $factories);
        if ($next && unexplained($findings[0])) {
            echo "\n  Known causes, each with a place to open, are listed next.\n";
        }
        humanNext($next, $totals['wall_ns'], $explained, $factories);
    } else {
        $minMs = number_format((float) $doc['min_ms'], 3, '.', '');
        printf("\nNothing above %s ms stands out.\n", rtrim(rtrim($minMs, '0'), '.'));
    }

    echo "\nSLOWEST TESTS\n";
    foreach (array_slice($doc['slowest'], 0, 3) as $test) {
        printf(" %7s  %s%s\n", duration($test['wall_ns']), testName($test), testCpu($test));
    }

    $layers = array_filter($totals['layers_ns']);
    arsort($layers);
    $shares = [];
    foreach (array_slice($layers, 0, 5, true) as $layer => $ns) {
        $shares[] = layerName($layer) . ' ' . share($ns, $totals['wall_ns']);
    }
    echo "\nWHERE TEST TIME WENT\n";
    printParagraph(implode(', ', $shares), 2);
    if (isset($totals['cpu_ns'])) {
        printParagraph(suiteCpu($totals, $doc['database_drivers'] ?? []), 2);
    }
    $unexplained = array_filter(array_slice($findings, 1, null, true), unexplained(...));
    if ($unexplained) {
        printParagraph('No specific cause found for ' . implode(', ', array_map(layerName(...), array_column($unexplained, 'layer'))) . '.', 2);
    }
    if ($doc['database_drivers'] ?? []) {
        printParagraph('Database drivers: ' . implode(', ', $doc['database_drivers']), 2);
    }

    if ($findings) {
        // Neither listed nor named above.
        $rest = array_column(array_diff_key($findings, [0 => true], $next, $unexplained), 'exposed_ns');
        echo "\n";
        printParagraph('Times can overlap. They show where to look, not how much you will save.' . match (true) {
            $rest !== [] => ' ' . quantity(count($rest), 'more finding') . ' in the JSON report (--out FILE), the largest of ' . duration(max($rest)) . '.',
            $next !== [] => ' Advice for every finding is in the JSON report (--out FILE).',
            default => '',
        });
    }
}

/**
 * @param array<string, mixed> $f The report's first finding: people and agents start at the same place.
 * @param array<string, int> $explained
 * @param array<string, string> $factories
 */
function humanFirst(array $f, int $testTime, array $explained, array $factories): void
{
    $factory = isset($f['factory']) ? ": {$factories[$f['factory']]}," : ':';
    echo "\nSTART HERE\n";
    printParagraph(sprintf('%s%s %s, %s of test time%s', findingTitle($f), $factory, duration($f['exposed_ns']),
        share($f['exposed_ns'], $testTime), overlapNote($f, $explained)), 2);
    $files = quantity($f['files'], 'file');
    printf("  %s\n\n", match (true) {
        isset($f['cases']) => quantity($f['cases'], 'test') . " in $files",
        $f['files'] === 1 => "In $files",
        default => "Spread over $files",
    });

    $top = $f['top_files'][0] ?? null;
    if ($top !== null) {
        printRow('Cause', unexplained($f) ? rtrim(NO_CAUSE) : $f['advice']);
    }
    $place = findingPlace($f);
    printf("  %-9s%s\n", 'Open', $place);
    if ($top !== null) {
        printRow('', sprintf('Heaviest file: %s of the %s, in %s', duration($top['layer_ns']), duration($f['exposed_ns']),
            quantity($top['tests'], 'test')));
        if (unexplained($f)) {
            printRow('Check', str_replace(NO_CAUSE, '', $f['advice']));
        }
        return;
    }
    $example = testName($f['examples'][0]);
    if ($example !== $place) {
        printf("  %-9s%s\n", 'Seen in', $example);
    }
    printRow('Try', $f['advice']);
}

/** A layer's time without a cause: only its files are known.
 * @param array<string, mixed> $f
 */
function unexplained(array $f): bool
{
    return isset($f['top_files']) && str_starts_with($f['advice'], NO_CAUSE);
}

/** The next known causes in rank order, plus the first N+1 candidate after them: repeated reads matter even when they are fast.
 * Layers without a cause are only named beside the layer times: a list of causes to try must not end before the large ones.
 * @param list<array<string, mixed>> $findings
 * @return array<int, array<string, mixed>> By their position in the report.
 */
function nextFindings(array $findings): array
{
    $known = array_filter($findings, static fn(array $f, int $i): bool => $i > 0 && !unexplained($f), ARRAY_FILTER_USE_BOTH);
    $rest = array_filter(array_slice($known, NEXT_FINDINGS, null, true), counted(...));
    return array_slice($known, 0, NEXT_FINDINGS, true) + array_slice($rest, 0, 1, true);
}

/**
 * @param array<int, array<string, mixed>> $next
 * @param array<string, int> $explained
 * @param array<string, string> $factories
 */
function humanNext(array $next, int $testTime, array $explained, array $factories): void
{
    if (!$next) {
        return;
    }
    echo "\nTHEN\n";
    foreach (array_values($next) as $i => $f) {
        $factory = isset($f['factory']) ? ": {$factories[$f['factory']]}" : '';
        printf(' %6s  ', share($f['exposed_ns'], $testTime));
        $why = $i === NEXT_FINDINGS ? ', listed for its count: a slower database makes it cost more' : '';
        echo wrapped(sprintf('%s%s (%s%s%s)', findingTitle($f), $factory, duration($f['exposed_ns']), overlapNote($f, $explained), $why), 9), "\n";
        echo str_repeat(' ', 9), findingPlace($f), "\n";
    }
}

/** Findings rank by the time other findings do not already cover: say when that is much less than the time shown.
 * @param array<string, mixed> $f
 * @param array<string, int> $explained
 */
function overlapNote(array $f, array $explained): string
{
    return max(0, weight($f, $explained)) <= 0.8 * $f['exposed_ns'] ? ', overlaps other findings' : '';
}

/** Short names of the factory classes on screen, in full when two of them would read the same.
 * @param list<array<string, mixed>> $findings
 * @return array<string, string>
 */
function factoryNames(array $findings): array
{
    $short = [];
    foreach (array_column($findings, 'factory') as $class) {
        $short[$class] = substr($class, (int) strrpos("\\$class", '\\'));
    }
    $uses = array_count_values($short);
    foreach ($short as $class => $name) {
        $short[$class] = $uses[$name] > 1 ? $class : $name;
    }
    return $short;
}

/** What happens, in plain words; kinds from a newer report keep their JSON name.
 * @param array<string, mixed> $f
 */
function findingTitle(array $f): string
{
    $scope = $f['scope'] ?? '';
    return match ($f['kind']) {
        'dataset_churn' => 'Setup repeated for every data set',
        'destructive_db_reset' => 'Tables created, changed or emptied ' . ($scope === 'body' ? 'inside' : 'around') . ' tests',
        'explicit_gc' => 'Garbage collection requested ' . quantity($f['calls'], 'time') . (isset($f['packages']) ? " by {$f['packages'][0]}" : ''),
        'factory_cascade' => 'Factories building related records',
        'factory_loop' => 'Many separate factory builds in one test',
        'gc_thrashing' => 'Frequent garbage collection',
        'growing_managed_set' => 'Doctrine flushes scanning more and more entities',
        'heavy_identity_map' => 'Doctrine flushes rescanning many entities',
        'hotspot' => layerTitle($f['layer']),
        'kernel_reboot_churn' => 'App booted several times in one test',
        'lazy_loading' => 'Related records loaded one at a time',
        'memory_retention' => 'Memory kept between tests',
        'outbound_http' => 'Outbound HTTP requests',
        'over_booted_test' => 'App boots in tests that may not need them',
        'password_hashing' => 'Password hashing',
        'profiler_in_test' => 'Debug data collected during tests',
        'repeated_fixture_world' => 'Similar setup repeated in ' . quantity($f['cases'], 'test'),
        'repeated_reads' => sprintf('Same SELECT repeated up to %s times in one %s', number_format($f['peak_select_count']), match ($scope) {
            'request' => 'request',
            'factory' => 'test, from factories',
            default => 'test',
        }),
        'shared_lifecycle' => 'Shared ' . ($scope === 'setup' ? 'setUp()' : 'tearDown()') . ' code',
        'sleep' => 'Tests sleeping',
        'slow_sql' => 'SQL calls of 250 ms or more',
        default => $f['kind'],
    };
}

/** The file to open: the calling line, the finding's file, the heaviest file, or the first example's calling line or test.
 * @param array<string, mixed> $f
 */
function findingPlace(array $f): string
{
    $place = $f['site'] ?? $f['file'] ?? $f['top_files'][0]['file'] ?? $f['examples'][0]['site'] ?? null;
    return $place !== null ? reportLabel($place) : testName($f['examples'][0]);
}

function layerName(string $layer): string
{
    return LAYER_NAMES[$layer] ?? $layer;
}

/** A layer name that starts a line; method names keep their case. */
function layerTitle(string $layer): string
{
    $name = layerName($layer);
    return str_contains($name, '()') ? $name : ucfirst($name);
}

/** @param array<string, mixed> $test */
function testName(array $test): string
{
    return reportLabel("{$test['file']}::{$test['method']}");
}

/** Computing or waiting: the CPU beside a slow test's time.
 * @param array<string, mixed> $test
 */
function testCpu(array $test): string
{
    if (!isset($test['cpu_ns'])) {
        return '';
    }
    $children = $test['child_cpu_ns'] ?? 0;
    return ' (CPU ' . duration($test['cpu_ns']) . ($children ? ', child processes ' . duration($children) : '') . ')';
}

/** @param array<string, mixed> $totals
 * @param list<string> $drivers
 */
function suiteCpu(array $totals, array $drivers): string
{
    $children = $totals['child_cpu_ns'];
    // SQLite runs inside PHP; any other database computes where Dawdle cannot see it.
    return sprintf('PHP used %s of CPU, %s of test time%s%s.', duration($totals['cpu_ns']), share($totals['cpu_ns'], $totals['wall_ns']),
        $children ? ', and its child processes ' . duration($children) : '',
        array_diff($drivers, ['sqlite']) ? '; the database server\'s CPU is not visible' : '');
}

function duration(int $ns): string
{
    return match (true) {
        // From here milliseconds would round up to 1000.
        $ns >= 999_500_000 => number_format($ns / 1e9, 1) . ' s',
        $ns >= 1_000_000 => round($ns / 1e6) . ' ms',
        $ns > 0 => '<1 ms',
        default => '0 ms',
    };
}

function share(int $ns, int $total): string
{
    $percent = 100 * $ns / max(1, $total);
    return $percent < .1 ? '<0.1%' : sprintf('%.1f%%', $percent);
}

function quantity(int $n, string $one, ?string $many = null): string
{
    return number_format($n) . ' ' . ($n === 1 ? $one : $many ?? "{$one}s");
}

/** Wraps prose whose first line already starts at the given column. */
function wrapped(string $text, int $indent = 0): string
{
    return wordwrap(reportLabel($text), TERMINAL_WIDTH - $indent, "\n" . str_repeat(' ', $indent));
}

function printParagraph(string $text, int $indent = 0): void
{
    echo str_repeat(' ', $indent), wrapped($text, $indent), "\n";
}

function printRow(string $label, string $text): void
{
    printf("  %-9s%s\n", $label, wrapped($text, 11));
}

/** @param list<string> $lines */
function printWarningList(string $title, array $lines): void
{
    printParagraph("WARNING: $title" . ($lines ? ':' : '.'));
    foreach ($lines as $line) {
        echo '  ', wrapped($line, 4), "\n";
    }
}

/** Reports can come from other checkouts: keep printable UTF-8 and replace control codes and invalid bytes.
 * Matches bytes, since the u modifier rejects a whole string for one invalid byte.
 */
function reportLabel(string $value): string
{
    $printable = '[\x20-\x7E]|\xC2[\xA0-\xBF]|[\xC3-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
        . '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';
    return (string) preg_replace("/(?:$printable)++(*SKIP)(*FAIL)|\xC2[\x80-\x9F]|./s", '?', $value);
}
