#!/bin/sh
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$root"
umask 077
tmp=$(mktemp -d "${TMPDIR:-/tmp}/dawdle-test.XXXXXXXX")
trap 'rm -rf -- "$tmp"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
tmp=$(CDPATH= cd -- "$tmp" && pwd -P)
unset DAWDLE_SO DAWDLE_NEGATIVE
export XDG_CACHE_HOME="$tmp/cache"
. tests/projects.sh
for suite in $projects; do
    test -x "tests/projects/$suite/vendor/bin/dawdle" || {
        echo "Run sh tests/install.sh first: tests/projects/$suite is not installed" >&2; exit 2;
    }
done
php -n tests/analyzer.php
php -n tests/build.php
php -n tests/context.php
php -n tests/findings.php
php -n tests/terminal.php
php -n tests/runner.php
first=$(bin/dawdle --build)
test -f "$first"
test "$(CC=not-a-compiler bin/dawdle --build)" = "$first"
# Verify the conventional phpize route without generating files in the checkout.
cp -R ext "$tmp/ext"
(
    cd "$tmp/ext"
    trap 'rc=$?; if [ "$rc" != 0 ]; then cat "$tmp"/*.log >&2; fi' EXIT
    phpize >"$tmp/phpize.log"
    ./configure --enable-dawdle --with-php-config="${PHP_CONFIG:-php-config}" >"$tmp/configure.log"
    make -j2 CFLAGS="-O3 -Wall -Wextra -Werror" >"$tmp/make.log"
    NO_INTERACTION=1 REPORT_EXIT_STATUS=1 make test TESTS=tests/inactive.phpt >"$tmp/phpt.log"
    php -n -d extension="$tmp/ext/modules/dawdle.so" -r 'exit(phpversion("dawdle")==="0.10.0" ? 0 : 1);'
)
# Only the controller's private spool, pinned by identity, receives a trace.
spool="$tmp/spool"
mkdir -m 0700 "$spool"
id=$(php -n -r '$s = stat($argv[1]); echo "$s[dev]:$s[ino]";' "$spool")
case_in() { php -n -d "extension=$first" tests/fixtures/spool-case.php tests/projects/orm/vendor/autoload.php; }
test "$(DAWDLE_SPOOL_DIR="$spool" DAWDLE_SPOOL_ID=0:0 case_in)" = visible
DAWDLE_SPOOL_DIR=/nonexistent DAWDLE_SPOOL_ID="$id" case_in >/dev/null
chmod 0750 "$spool"
DAWDLE_SPOOL_DIR="$spool" DAWDLE_SPOOL_ID="$id" case_in >/dev/null
chmod 0700 "$spool"
# Collision's parent only passes the role on to its child.
test "$(DAWDLE_SPOOL_DIR="$spool" DAWDLE_SPOOL_ID="$id" DAWDLE_SERIAL_DEPTH=1 case_in)" = visible
test -z "$(ls -A "$spool")"
# The serial runner writes one closed trace and hides the spool from its children.
test "$(DAWDLE_SPOOL_DIR="$spool" DAWDLE_SPOOL_ID="$id" DAWDLE_SERIAL_DEPTH=0 case_in)" = hidden
set -- "$spool"/*
test $# = 1
tail -n 1 "$1" | grep -Fxq END
echo 'OK: compiler, reusable private cache, phpize, spool validation'

# Run one family's integration cases in its project and check every report.
integration() {
    case $1 in
        orm) tests='PrepareTest RuntimeTest RetentionTest RecoveryTest FiberTest FiberResetTest DepthTest ObservationTest AdapterTest ToolsTest KernelTest ComponentsTest DoctrineSuiteTest DoctrineDiagnosticsTest DoctrineReadsTest FoundryCascadeTest FoundryFactoryLoopTest FlushCascadeTest CallSiteTest SqlFloodTest RepeatedReadTimeTest DoctrineResetTest DriverTest CpuTest' ;;
        modern) tests='HookTest IsolationTest EcosystemTest LazyDatabaseTest MigrationsTest SchemaDumpTest TruncationTest LaravelSuiteTest LaravelBootTest LaravelCachedConfigTest LaravelCachedBootTest LaravelDiagnosticsTest CakeOrmTest PestFileTest LaravelReadsTest LazyFiberTest LaravelCascadeTest LaravelFactoryLoopTest InfrastructureTest TransportTest VendorPathTest SideEffectsTest IsolatedFixtureTest Lifecycle SharedReset HookTable PestLifecycle SharedChild DatasetChurn PestDatasetChurn' ;;
    esac
    # mysqli needs a MySQL or MariaDB server; CI provides one.
    if [ "$1" = orm ]; then
        if [ -n "${MYSQL_TEST_HOST-}" ]; then
            tests="$tests MysqliTest"
        else
            echo 'SKIP: MysqliTest (set MYSQL_TEST_HOST, _PORT, _USER, _PASSWORD and _DATABASE to run it)'
        fi
    fi
    for test in $tests; do
        runner=vendor/bin/phpunit
        directory=
        # Pest 4 requires its test directory to exist.
        case $test in PestFileTest|PestLifecycle|PestDatasetChurn) runner=vendor/bin/pest directory=--test-directory=../../integration ;; esac
        # A directory runs several test files that share hooks.
        target=../../integration/$test.php
        if [ -d "../../integration/$test" ]; then target=../../integration/$test; fi
        vendor/bin/dawdle --min-ms 0 --out "$out/$test.json" "$runner" ${directory:+"$directory"} --no-configuration \
            --bootstrap vendor/autoload.php "$target" >"$out/$test.log" 2>&1 || {
            cat "$out/$test.log" >&2; exit 1;
        }
        grep -q '^Dawdle: ' "$out/$test.log"
        grep -q '^START HERE$' "$out/$test.log"
        grep -q '^SLOWEST TESTS$' "$out/$test.log"
        if [ "$test" = RecoveryTest ]; then
            grep -q '^WARNING: 1 test left out of all times and findings:' "$out/$test.log"
            grep -q '^  1 test: fibers Dawdle cannot follow' "$out/$test.log"
        fi
        if [ "$test" = HookTable ]; then
            grep -q '^  1 test: shared setUp() and tearDown() code (over 64 hooks)' "$out/$test.log"
        fi
        if [ "$test" = IsolationTest ]; then
            grep -q 'add --process-isolation after the runner' "$out/$test.log"
        fi
        php ../../integration/check.php "$test" "$out/$test.json"
    done
}

orm_family() {
    cd "$root/tests/projects/$1"
    if [ "$1" = orm ]; then sh ../../cli.sh "$out"; fi
    sh ../../partial.sh "$out"
    integration orm

    # The test waits longer while its child processes use far more CPU: the comparison must not call that waiting less.
    # A loaded host can slow the children until time grows like CPU, so tests/diff.php checks when the note appears.
    # Three 300 ms children must reach at least 900 ms in head regardless of how much PHP startup costs in base.
    for side in '900 0 before' '1200 300 after'; do
        set -- $side
        WAIT_MS=$1 CHILD_MS=$2 vendor/bin/dawdle --out "$out/children-$3.json" vendor/bin/phpunit --no-configuration \
            --bootstrap vendor/autoload.php ../../fixtures/ParallelChildrenTest.php >"$out/children.log"
    done
    vendor/bin/dawdle diff --out "$out/children-diff.json" "$out/children-before.json" "$out/children-after.json" >"$out/children.log"
    php -n -r '
        $d = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        $note = $d["cpu_note"] ?? "Tests took 1% more time and used 1% more CPU (PHP + children).";
        $ok = preg_match("~^Tests took [\\d.]+% more time and used [\\d.]+% more CPU \\(PHP \\+ children\\)\\.~", $note)
            && !preg_match("~waited|regression|improvement~", $note) && $d["layers_ns"]["sleep"]["delta"] > 0
            && $d["totals"]["child_cpu_ns"]["head"] >= 900_000_000
            && $d["totals"]["child_cpu_ns"]["delta"] > 0;
        if (!$ok) {
            fwrite(STDERR, "FAIL: children that compute while the test waits: " . json_encode([$note, $d["totals"], $d["layers_ns"]["sleep"]]) . "\n");
        }
        exit($ok ? 0 : 1);' "$out/children-diff.json"
}

modern_family() {
    cd "$root"
    sh tests/artisan.sh "$out" "$1"
    sh tests/parallel.sh "$out" "$1"
    cd "$root/tests/projects/$1"
    integration modern

    # Global isolation must count the executing children, not the waiting parents.
    vendor/bin/dawdle --format=json vendor/bin/phpunit --process-isolation --no-configuration \
        --bootstrap vendor/autoload.php ../../integration/IsolationTest.php >"$out/isolated.json"
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        exit($j->workers === 2 && $j->totals->tests === 2 && !$j->totals->invalid_tests
            && array_sum((array) $j->totals->layers_ns) === $j->totals->wall_ns ? 0 : 1);' "$out/isolated.json"

    # Isolation from XML alone selects worker collection, so the children are profiled.
    printf '%s\n' '<phpunit processIsolation="true"/>' >"$out/isolated.xml"
    vendor/bin/dawdle --format=json vendor/bin/phpunit -c "$out/isolated.xml" \
        --bootstrap vendor/autoload.php ../../integration/IsolationTest.php >"$out/configured.json"
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        $o = $j->outside;
        // Children report their own bootstrap; the parent waiting on them reports nothing.
        exit($j->workers === 2 && $j->totals->tests === 2 && !$j->totals->invalid_tests
            && array_sum((array) $o->layers_ns) === $o->wall_ns && !$o->spawns && !isset($o->events->Wait) ? 0 : 1);' "$out/configured.json"

    # Only excluded cases: the report is still written, but Dawdle fails despite a green runner.
    rc=0
    vendor/bin/dawdle --out "$out/excluded.json" vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php \
        --filter testIsolated ../../integration/IsolationTest.php >"$out/excluded.log" 2>&1 || rc=$?
    test "$rc" = 2
    grep -q "no valid test cases" "$out/excluded.log"
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        exit($j->runner_exit === 0 && $j->totals->tests === 0 && $j->totals->invalid_tests === 1
            && array_column($j->excluded, "reason") === ["process_isolation"] ? 0 : 1);' "$out/excluded.json"

    # One isolated process per case: the same setup shape repeats only across traces.
    vendor/bin/dawdle --format=json --min-ms 0 vendor/bin/phpunit --process-isolation --no-configuration \
        --bootstrap vendor/autoload.php ../../integration/IsolatedFixtureTest.php >"$out/fixtures.json"
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        $w = array_values(array_filter($j["findings"], fn($f) => $f["kind"] === "repeated_fixture_world"));
        $x = $w[0]["examples"][0] ?? [];
        exit($j["workers"] === 6 && count($w) === 1 && $w[0]["cases"] === 3 && str_ends_with($w[0]["file"], "IsolatedFixtureTest.php")
            && $x["method"] === "testSameA" && $x["shared_cases"] === 3 && $x["processes"] === 3 && $x["setup_sql_ops"] === 30001
            && str_contains($w[0]["advice"], "each in its own process") ? 0 : 1);' "$out/fixtures.json"

    # A command in the bootstrap runs before the first case and names its caller, not its arguments.
    vendor/bin/dawdle --out "$out/outside.json" vendor/bin/phpunit --no-configuration \
        --bootstrap ../../fixtures/command-bootstrap.php ../../integration/IsolationTest.php --filter testInProcess >"$out/outside.log"
    grep -q '^Another .* ran outside the tests, .* of it before the first one' "$out/outside.log"
    grep -q '^Longest wait: .*command-bootstrap.php:[0-9]' "$out/outside.log"
    php -n -r '
        $raw = file_get_contents($argv[1]);
        $o = json_decode($raw, true, flags: JSON_THROW_ON_ERROR)["outside"];
        exit(!str_contains($raw, "canary") && $o["before_first_ns"] >= 1.1e9 && $o["spawns"] === 1
            && $o["layers_ns"]["process"] >= 1.1e9 && array_sum($o["layers_ns"]) === $o["wall_ns"]
            && $o["before_first_ns"] + $o["between_ns"] + $o["after_last_ns"] === $o["wall_ns"]
            && preg_match("~command-bootstrap\\.php:[1-9]\\d*$~", $o["max_wait_site"]) ? 0 : 1);' "$out/outside.json"
}

# Each generation of fixtures must fire every hook group on its own: a
# framework release that renames a hooked method fails here, not in silence.
for generation in '' -latest; do
    out=$tmp/reports$generation
    mkdir "$out"
    families=
    for family in orm modern; do
        case " $projects " in *" $family$generation "*) ;; *) continue ;; esac
        case $family in
            orm) orm_family "orm$generation" ;;
            modern) modern_family "modern$generation" ;;
        esac
        families="$families $family"
    done
    if [ "$families" = ' orm modern' ]; then
        php -n "$root/tests/hooks.php" "$root/ext/probe.h" "$out"
    fi
done
reports=$tmp/reports

cd "$root"
bin/dawdle diff --format json "$reports/DoctrineDiagnosticsTest.json" "$reports/LaravelDiagnosticsTest.json" >/dev/null
TMPDIR="$tmp" php -n tests/diff.php "$reports"
TMPDIR="$tmp" php -n tests/merge.php
bin/dawdle merge --out "$tmp/merged.json" "$reports/workers.json" "$reports/isolated.json" "$reports/LaravelCascadeTest.json"
bin/dawdle diff --format json "$tmp/merged.json" "$tmp/merged.json" >/dev/null
# Real outside blocks: a bootstrap command and isolated children's bootstraps add up across shards.
bin/dawdle merge --format json "$reports/outside.json" "$reports/configured.json" >"$tmp/outside-merged.json"
php -n -r '
    $read = static fn(string $path): array => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)["outside"];
    [$a, $b, $o] = array_map($read, array_slice($argv, 1));
    exit($o["wall_ns"] === $a["wall_ns"] + $b["wall_ns"] && $o["spawns"] === $a["spawns"] + $b["spawns"]
        && $o["sql_ops"] === $a["sql_ops"] + $b["sql_ops"] && array_sum($o["layers_ns"]) === $o["wall_ns"]
        && $o["before_first_ns"] + $o["between_ns"] + $o["after_last_ns"] === $o["wall_ns"]
        && $o["max_wait_ns"] === max($a["max_wait_ns"], $b["max_wait_ns"]) && $o["max_wait_site"] === $a["max_wait_site"] ? 0 : 1);' \
    "$reports/outside.json" "$reports/configured.json" "$tmp/outside-merged.json"
echo 'OK: merged outside blocks of real shards'
