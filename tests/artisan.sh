#!/bin/sh
# Collision discovers Pest through Composer; test both branches of its real command.
set -eu
out=$1
vendor=$PWD/tests/projects/modern/vendor
app=$out/artisan-app
cp -R tests/fixtures/artisan "$app"
cd "$app"
mkdir -p bootstrap/cache storage/logs
# Pest derives its project root from the real path of its executable. Linking
# all of vendor would turn the temporary path into part of the test namespace.
mkdir -p vendor/pestphp/pest/bin
ln -s "$vendor/autoload.php" "$vendor/composer" "$vendor/bin" vendor/
cp "$vendor/pestphp/pest/bin/pest" vendor/pestphp/pest/bin/

run() {
    want=$1; shift
    rc=0
    "$@" >"$out/stdout" 2>"$out/stderr" </dev/null || rc=$?
    if [ "$rc" != "$want" ]; then
        cat "$out/stderr" "$out/stdout" >&2
        echo "Expected exit $want, got $rc: $*" >&2
        exit 1
    fi
}

# One complete JSON document; an extra footer, runner banner or unfiltered case fails.
check() {
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        $t = $j->totals;
        exit($j->schema === "dawdle/1" && $j->runner_exit === (int) $argv[2]
            && $t->tests === (int) $argv[3] && !$t->invalid_tests && !$t->clipped_tests
            && $t->wall_ns > 0 && array_sum((array) $t->layers_ns) === $t->wall_ns
            && ($argv[4] === "pest" ? $t->pest_tests === $t->tests : $j->slowest[0]->method === $argv[4])
            ? 0 : 1);' "$out/stdout" "$@"
}

# --parallel must reach the real runner: observed workers, exact cases and runner exit.
parallel() {
    want=$1 cases=$2 workers=$3 filter=$4
    run "$want" "$cli" --format=json --min-ms 0 php artisan test --parallel --processes=2 --filter "$filter"
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        $t = $j->totals;
        $found = array_column($j->slowest, "method");
        sort($found);
        exit($j->schema === "dawdle/1" && $j->workers === (int) $argv[4] && is_string($j->scope)
            && $j->runner_exit === (int) $argv[2] && $j->runner_ns > 0
            && $t->tests === count($found) && !$t->invalid_tests && !$t->clipped_tests
            && implode("|", $found) === $argv[3]
            && $t->wall_ns > 0 && array_sum((array) $t->layers_ns) === $t->wall_ns ? 0 : 1);' \
        "$out/stdout" "$want" "$cases" "$workers" || {
        cat "$out/stderr" "$out/stdout" >&2
        echo "Unexpected parallel report for $filter" >&2
        exit 1
    }
}

classic() {
    run 0 php artisan test --without-tty --no-ansi --filter testClassicPasses
    grep -q '1 passed' "$out/stdout"
    run 1 php artisan test --without-tty --no-ansi --filter testClassicFails
    run 0 env ARTISAN_HELPER=1 "$cli" --format=json php artisan test --filter testClassicPasses
    check 0 1 testClassicPasses
    grep -q 'passed' "$out/stderr"
    run 1 "$cli" --format json php artisan test --without-tty --no-ansi --filter testClassicFails
    check 1 1 testClassicFails
    grep -q 'failed' "$out/stderr"
    run 0 "$cli" php artisan test --filter testClassicPasses --without-tty --no-ansi
    grep -q '^Dawdle | 1 case |' "$out/stdout"
    grep -q 'ClassicTest.php::testClassicPasses' "$out/stdout"
}

cli=vendor/bin/dawdle
pest='__pest_evaluable_it_runs_a_Pest_dataset'
parallel 0 "$pest|$pest|testClassicPasses" 2 'testClassicPasses|Pest dataset'
parallel 1 'testClassicFails|testClassicPasses' 1 testClassic
classic
run 0 "$cli" --format=json php artisan test -ddisplay_errors=1 --filter 'runs a Pest dataset'
check 0 2 pest
mkdir "$out/custom ini"
echo 'precision=13' >"$out/custom ini/custom.ini"
scan="${PHP_INI_SCAN_DIR-}:$out/custom ini"
run 0 env PHP_INI_SCAN_DIR="$scan" EXPECTED_SCAN="$scan" "$cli" --format=json php artisan test --filter testGrandchildIsClean
check 0 1 testGrandchildIsClean
echo 'OK: Laravel artisan test (Collision + Pest, filters, failure, JSON, FD handoff and parallel workers)'

# Assemble a PHPUnit-only app offline using the same installed versions. Copy
# packages so PHPUnit's __DIR__-relative autoloader cannot pick up Pest.
rm -r vendor
rm tests/PestStyleTest.php bootstrap/cache/*.php
php -n -r '
    $packages = json_decode(file_get_contents($argv[1]."/composer/installed.json"), true, flags: JSON_THROW_ON_ERROR);
    $versions = array_column($packages["packages"], "version", "name");
    echo json_encode([
        "repositories" => [
            ["type" => "path", "url" => $argv[1]."/*/*", "options" => ["versions" => $versions, "symlink" => false]],
            ["packagist.org" => false],
        ],
        "require" => array_intersect_key($versions, array_flip(["brianium/paratest", "laravel/framework", "nunomaduro/collision", "phpunit/phpunit"])),
    ], JSON_THROW_ON_ERROR);' "$vendor" >composer.json
run 0 env COMPOSER_DISABLE_NETWORK=1 composer install --no-scripts --no-plugins --no-interaction --no-progress
test ! -e vendor/pestphp/pest
cli=$vendor/bin/dawdle
parallel 0 testClassicPasses 1 testClassicPasses
parallel 1 'testClassicFails|testClassicPasses' 1 testClassic
classic
echo 'OK: Laravel artisan test (Collision + PHPUnit)'
