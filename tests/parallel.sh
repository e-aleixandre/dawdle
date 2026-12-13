#!/bin/sh
# Real ParaTest and Pest --parallel runs through Dawdle. Pest rejects ParaTest in
# its own vendor tree, so ParaTest gets a PHPUnit-only project built offline.
set -eu
out=$1
vendor=$PWD/tests/projects/modern/vendor

# Assert the exit status, then the one JSON document: 2 workers, the exact
# cases, layers adding up to case time, and the sleeps of the passing cases.
profile() {
    want=$1 cases=$2 sleepers=$3; shift 3
    rc=0
    "$vendor/bin/dawdle" --format=json --min-ms 0 "$@" >"$out/stdout" 2>"$out/stderr" </dev/null || rc=$?
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        $t = $j->totals;
        $found = array_map(fn ($c) => "$c->file::$c->method", $j->slowest);
        sort($found);
        exit($j->schema === "dawdle/1" && $j->workers === 2 && is_string($j->scope) && $j->scope !== ""
            && $j->runner_exit === (int) $argv[2] && $j->runner_ns > 0
            && $t->tests === count($found) && !$t->invalid_tests && !$t->clipped_tests
            && implode("|", $found) === $argv[3]
            && $t->wall_ns > 0 && array_sum((array) $t->layers_ns) === $t->wall_ns
            && $t->layers_ns->sleep >= 2e8 * (int) $argv[4] ? 0 : 1);' \
        "$out/stdout" "$want" "$cases" "$sleepers" || rc=99
    if [ "$rc" != "$want" ]; then
        cat "$out/stderr" "$out/stdout" >&2
        echo "Unexpected exit or report (exit $rc): $*" >&2
        exit 1
    fi
}

app=$out/paratest-app
cp -R tests/fixtures/parallel "$app"
rm "$app/tests/GammaTest.php"
cd "$app"
php -n -r '
    $packages = json_decode(file_get_contents($argv[1]."/composer/installed.json"), true, flags: JSON_THROW_ON_ERROR);
    $versions = array_column($packages["packages"], "version", "name");
    echo json_encode([
        "repositories" => [
            ["type" => "path", "url" => $argv[1]."/*/*", "options" => ["versions" => $versions, "symlink" => false]],
            ["packagist.org" => false],
        ],
        "require" => array_intersect_key($versions, array_flip(["brianium/paratest", "phpunit/phpunit"])),
    ], JSON_THROW_ON_ERROR);' "$vendor" >composer.json
COMPOSER_DISABLE_NETWORK=1 composer install --no-scripts --no-plugins --no-interaction --no-progress >"$out/composer.log" 2>&1 ||
    { cat "$out/composer.log" >&2; exit 1; }
paratest='vendor/bin/paratest --processes=2 --no-progress --colors=never'
alpha='tests/AlphaTest.php::testAlphaFails|tests/AlphaTest.php::testAlphaPasses'
beta='tests/BetaTest.php::testBetaFails|tests/BetaTest.php::testBetaPasses'
profile 0 'tests/AlphaTest.php::testAlphaPasses|tests/BetaTest.php::testBetaPasses' 2 $paratest --filter Passes
profile 1 "$alpha|$beta" 2 $paratest
# Workers themselves can launch isolated tests through XML. The waiting
# parent must not contribute a second copy of the isolated case.
sed 's/<phpunit /<phpunit processIsolation="true" /' phpunit.xml > isolated.xml
profile 0 'tests/AlphaTest.php::testAlphaPasses|tests/BetaTest.php::testBetaPasses' 2 $paratest -c isolated.xml --filter Passes
echo 'OK: ParaTest (2 workers, exact cases, exit codes)'

# Pest takes its project root from its executable's real path; copy it, link the rest.
app=$out/pest-app
cp -R "$OLDPWD/tests/fixtures/parallel" "$app"
cd "$app"
mkdir -p vendor/pestphp/pest/bin
ln -s "$vendor/autoload.php" "$vendor/composer" "$vendor/bin" vendor/
cp "$vendor/pestphp/pest/bin/pest" vendor/pestphp/pest/bin/
gamma='tests/GammaTest.php::__pest_evaluable_it_runs_a_Pest_dataset'
profile 0 "tests/AlphaTest.php::testAlphaPasses|tests/BetaTest.php::testBetaPasses|$gamma|$gamma" 4 \
    vendor/bin/pest --parallel --processes=2 --filter 'Dataset|Passes'
profile 1 "$alpha|$beta|$gamma|$gamma" 4 vendor/bin/pest --parallel --processes=2
echo 'OK: Pest --parallel (2 workers, exact cases, exit codes)'
