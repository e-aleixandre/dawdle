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
for suite in orm modern; do
    test -x "tests/projects/$suite/vendor/bin/dawdle" || {
        echo "Run composer install -d tests/projects/$suite first" >&2; exit 2;
    }
done
php -n tests/analyzer.php
php -n tests/context.php
php -n tests/signals.php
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
    php -n -d extension="$tmp/ext/modules/dawdle.so" -r 'exit(phpversion("dawdle")==="0.1.0" ? 0 : 1);'
)
DAWDLE_PIPE=123456 php -n -d "extension=$first" -r 'exit(extension_loaded("dawdle") ? 0 : 1);'
# The controller may choose a different inherited descriptor.
DAWDLE_PIPE=7 php -n -d "extension=$first" -r 'exit(0);' 7>&1 | grep -Fxq END
echo 'OK: compiler, reusable private cache, phpize, pipe validation'
sh tests/artisan.sh "$tmp"
sh tests/parallel.sh "$tmp"
cd "$root/tests/projects/orm"
sh ../../cli.sh "$tmp"
for suite in orm modern; do
    cd "$root/tests/projects/$suite"
    case $suite in
        orm) tests='PrepareTest RuntimeTest RetentionTest RecoveryTest DepthTest ObservationTest AdapterTest ToolsTest KernelTest DoctrineSuiteTest DoctrineDiagnosticsTest DoctrineReadsTest FoundryCascadeTest' ;;
        modern) tests='HookTest IsolationTest EcosystemTest LazyDatabaseTest MigrationsTest TruncationTest LaravelSuiteTest LaravelDiagnosticsTest CakeOrmTest PestFileTest LaravelReadsTest LaravelCascadeTest InfrastructureTest TransportTest SideEffectsTest' ;;
    esac
    for test in $tests; do
        runner=vendor/bin/phpunit
        if [ "$test" = PestFileTest ]; then runner=vendor/bin/pest; fi
        vendor/bin/dawdle --min-ms 0 --out "$tmp/$test.json" "$runner" --no-configuration \
            --bootstrap vendor/autoload.php "../../integration/$test.php" >"$tmp/$test.log" 2>&1 || {
            cat "$tmp/$test.log" >&2; exit 1;
        }
        grep -q '^Dawdle |' "$tmp/$test.log"
        grep -q '^Slowest tests:' "$tmp/$test.log"
        if [ "$test" = RecoveryTest ]; then
            grep -q 'partial report; 1 invalid' "$tmp/$test.log"
            grep -q 'testFiber (Fiber switch' "$tmp/$test.log"
        fi
        if [ "$test" = IsolationTest ]; then
            grep -q 'disable PHPUnit process isolation' "$tmp/$test.log"
        fi
        php ../../integration/check.php "$test" "$tmp/$test.json"
    done
done

# Global isolation must count the executing children, not the waiting parents.
vendor/bin/dawdle --format=json vendor/bin/phpunit --process-isolation --no-configuration \
    --bootstrap vendor/autoload.php ../../integration/IsolationTest.php >"$tmp/isolated.json"
php -n -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    exit($j->workers === 2 && $j->totals->tests === 2 && !$j->totals->invalid_tests
        && array_sum((array) $j->totals->layers_ns) === $j->totals->wall_ns ? 0 : 1);' "$tmp/isolated.json"

printf '%s\n' '<phpunit processIsolation="true"/>' >"$tmp/isolated.xml"
vendor/bin/dawdle --format=json vendor/bin/phpunit -c "$tmp/isolated.xml" \
    --bootstrap vendor/autoload.php ../../integration/IsolationTest.php >"$tmp/parent.json"
php -n -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    exit($j->totals->tests === 0 && $j->totals->invalid_tests === 2
        && array_column($j->excluded, "reason") === ["process_isolation", "process_isolation"] ? 0 : 1);' "$tmp/parent.json"

cd "$root"
bin/dawdle diff --format json "$tmp/DoctrineDiagnosticsTest.json" "$tmp/LaravelDiagnosticsTest.json" >/dev/null
TMPDIR="$tmp" php -n tests/diff.php "$tmp"
TMPDIR="$tmp" php -n tests/merge.php
bin/dawdle merge --out "$tmp/merged.json" "$tmp/workers.json" "$tmp/isolated.json" "$tmp/LaravelCascadeTest.json"
bin/dawdle diff --format json "$tmp/merged.json" "$tmp/merged.json" >/dev/null
