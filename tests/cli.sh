#!/bin/sh
# Run inside the ORM Composer project via the real generated binary proxy.
set -eu
out=$1
cli=vendor/bin/dawdle
fixture=../../fixtures/ExitTest.php
expect() {
    expected=$1; shift
    actual=0
    "$@" >"$out/stdout" 2>"$out/stderr" || actual=$?
    if [ "$expected" != "$actual" ]; then
        cat "$out/stderr" "$out/stdout" >&2
        echo "Expected exit $expected; got $actual: $*" >&2
        exit 1
    fi
}
expect 0 "$cli" --help
grep -q -- '--min-ms' "$out/stdout"
expect 0 "$cli" --version
grep -Fxq 'Dawdle 0.10.0' "$out/stdout"
expect 2 "$cli" --format bad vendor/bin/phpunit
expect 2 "$cli" --min-ms -1 vendor/bin/phpunit
expect 2 "$cli" --out missing-dir/result.json vendor/bin/phpunit
expect 2 "$cli" no-such-runner
grep -q 'Runner not found: no-such-runner\. Check the path or install it\.' "$out/stderr"
expect 2 "$cli" vendor/bin/pest
grep -q 'Runner not found: vendor/bin/pest\. Check the path or install it\.' "$out/stderr"
# A runner path is printed on one line of valid UTF-8, whatever bytes it has.
printable() {
    expect 2 "$cli" "$1"
    test "$(wc -l <"$out/stderr")" -eq 1
    php -n -r 'exit(preg_match("//u", file_get_contents($argv[1])) === 1 ? 0 : 1);' "$out/stderr"
}
printable "$(printf 'Caf\351\nx.php')"
grep -q 'Runner not found: Caf??x\.php\. .*starts PHPUnit or Pest, use --children\.' "$out/stderr"
# A directory is not a readable runner. APFS rejects names that are not UTF-8.
unreadable=$out/$(printf 'Dir\351\nx')
mkdir "$unreadable" 2>/dev/null || { unreadable=$out/$(printf 'Dir\nx'); mkdir "$unreadable"; }
printable "$unreadable"
grep -q 'Expected a readable PHP runner.*/Dir??*x\. ' "$out/stderr"
expect 2 env DAWDLE_SO="$out/missing.so" "$cli" --build
expect 2 env XDG_CACHE_HOME="$out/no-headers" PHP_CONFIG=absent-php-config "$cli" --build
grep -q 'development headers' "$out/stderr"
expect 2 env XDG_CACHE_HOME="$out/no-cc" CC=absent-cc "$cli" --build
grep -q 'compiler' "$out/stderr"
expect 2 env XDG_CACHE_HOME="$out/no-both" PHP_CONFIG=absent-php-config CC=absent-cc "$cli" --build
grep -q 'Missing absent-php-config and absent-cc\.' "$out/stderr"
# Successful build hides compiler warnings; failed build preserves compiler output even under > log 2>&1.
cat >"$out/cc-warn" <<'SH'
#!/bin/sh
echo "synthetic-header.h:1: warning: unused parameter 's' [-Wunused-parameter]" >&2
exec cc "$@"
SH
chmod +x "$out/cc-warn"
expect 0 env XDG_CACHE_HOME="$out/warn-cache" CC="$out/cc-warn" "$cli" --build
test ! -s "$out/stderr"
cat >"$out/cc-fail" <<'SH'
#!/bin/sh
echo "synthetic-error.c:42:1: error: expected ';' before '}' token" >&2
exit 1
SH
chmod +x "$out/cc-fail"
rc=0
XDG_CACHE_HOME="$out/fail-cache" CC="$out/cc-fail" "$cli" --build >"$out/fail-combined.log" 2>&1 || rc=$?
test "$rc" = 2
grep -q "synthetic-error.c:42:1: error:" "$out/fail-combined.log"
grep -q 'Compilation failed' "$out/fail-combined.log"
expect 0 "$cli" --format json --min-ms=0.1 --out "$out/result with spaces.json" -- vendor/bin/phpunit --no-configuration --filter testExitStatus "$fixture"
cmp "$out/stdout" "$out/result with spaces.json"
grep -q 'PHPUnit' "$out/stderr"
php -r '$j=json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR); exit($j->schema==="dawdle/2" && $j->min_ms===0.1 && is_array($j->findings) && !isset($j->signals) && is_array($j->frameworks) && $j->totals->tests===1 && !$j->runner_exit ? 0 : 1);' "$out/stdout"
cp "$out/stdout" "$out/reference"
expect 2 "$cli" --out "$out/result with spaces.json" vendor/bin/phpunit "$fixture"
cmp "$out/reference" "$out/result with spaces.json"
expect 1 env DAWDLE_NEGATIVE=1 "$cli" --format=json vendor/bin/phpunit --no-configuration "$fixture"
php -r '$j=json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR); exit($j->runner_exit===1 && $j->totals->tests===1 ? 0 : 1);' "$out/stdout"
# Feed actual successful and failing PHPUnit reports back through the installed proxy.
cp "$out/stdout" "$out/failed.json"
expect 0 env DAWDLE_SO="$out/missing.so" "$cli" diff --format=json "$out/reference" "$out/failed.json"
php -n -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    exit($j->schema === "dawdle-diff/2" && $j->base->runner_exit === 0 && $j->head->runner_exit === 1
        && str_contains(implode(" ", $j->warnings), "runner_exit") && count((array) $j->files) === 1 ? 0 : 1);
' "$out/stdout"
# Invalid metadata and impossible case references must not produce findings.
php -n -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    $s = $j->slowest[0];
    $j->findings = [["kind" => "sleep", "exposed_ns" => 1, "cases" => 1, "files" => 1, "framework" => "generic",
        "examples" => [["file" => $s->file, "method" => $s->method, "case_index" => 2, "exposed_ns" => 1]]]];
    file_put_contents($argv[2], json_encode($j));
' "$out/reference" "$out/impossible.json"
expect 2 "$cli" diff --format=json "$out/reference" "$out/impossible.json"
test ! -s "$out/stdout"
expect 2 "$cli" --out "$out/empty.json" vendor/bin/phpunit --no-configuration --filter nonExistentCase "$fixture"
test ! -e "$out/empty.json"
printf '%s\n' '<?php exit(23);' >"$out/error.php"
expect 23 "$cli" "$out/error.php"

# --help/--version anywhere among Dawdle's own options, even with a runner or bad values after.
expect 0 "$cli" --php --help /usr/bin/php vendor/bin/phpunit
expect 0 "$cli" --help --php /missing
expect 0 env PHP_BINARY=/missing "$cli" vendor/bin/phpunit --help
grep -q -- '--min-ms' "$out/stdout"
expect 0 "$cli" --help vendor/bin/phpunit
grep -q -- '--php' "$out/stdout"
expect 0 "$cli" --format json -h no-such-runner
expect 0 "$cli" --min-ms 5 --version vendor/bin/phpunit
grep -Fxq 'Dawdle 0.10.0' "$out/stdout"
expect 0 "$cli" --bogus --help
expect 0 "$cli" vendor/bin/phpunit --help
grep -q -- '--min-ms' "$out/stdout"
expect 2 "$cli" --bogus
grep -q 'Unknown option --bogus' "$out/stderr"
expect 2 "$cli"
expect 2 "$cli" php vendor/bin/phpunit
grep -q 'Drop the leading php' "$out/stderr"
expect 2 "$cli" php artisan test
grep -q 'Runner not found: artisan\. Check the path or install it\.' "$out/stderr"
expect 2 "$cli" --parallel
grep -q 'Unknown option' "$out/stderr"
printf '%s\n' '<?php file_put_contents(getenv("DAWDLE_MARK"), "ran");' >"$out/mark.php"
cp "$out/mark.php" "$out/artisan"
expect 2 env DAWDLE_MARK="$out/marker" "$cli" php "$out/artisan" migrate
test ! -e "$out/marker"
# Failing before Collision spawns the runner must not hang or publish JSON.
cp "$out/error.php" "$out/artisan"
expect 23 "$cli" --format=json php "$out/artisan" test
test ! -s "$out/stdout"
grep -q 'No test cases observed.*startup\. If Collision.*use vendor/bin/phpunit' "$out/stderr"
rm -f "$out/marker"
expect 2 env DAWDLE_MARK="$out/marker" "$cli" -- "$out/mark.php" -- --parallel
test -e "$out/marker"
grep -q 'No test cases observed' "$out/stderr"

# Workers overlap inside PHPUnit even on one core. Detect lost data even if
# the coordinator hides a SIGKILL and returns success. Clean up both ways.
spool="$out/spool tmp"
mkdir "$spool"
expect 0 env TMPDIR="$spool" DAWDLE_SERIAL_DEPTH=0 "$cli" --format=json --min-ms 0 ../../fixtures/workers.php --parallel
php -n -r '
    $r = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $t = $r["totals"];
    $ids = array_column($r["slowest"], "case_index");
    sort($ids);
    exit($r["workers"] === 4 && $r["runner_exit"] === 0 && !$r["partial"] && $t["tests"] === 8 && !$t["invalid_tests"]
        && $ids === range(1, 8) && array_sum(array_column(array_filter($r["findings"], fn($f) => $f["kind"] === "sleep"), "cases")) === 4
        && $t["sleeps"] === 4
        && count($r["files"]) === 1 && reset($r["files"])["tests"] === 8
        && array_sum($t["layers_ns"]) === $t["wall_ns"] ? 0 : 1);' "$out/stdout"
cp "$out/stdout" "$out/workers.json"
expect 0 "$cli" diff "$out/workers.json" "$out/workers.json"
# A killed worker: keep the other workers' cases, mark the report and fail.
expect 2 env TMPDIR="$spool" "$cli" --format=json --out "$out/truncated.json" ../../fixtures/workers.php --parallel --kill
grep -q 'partial report; 1 test process' "$out/stderr"
cmp "$out/stdout" "$out/truncated.json"
php -n -r '
    $r = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    exit($r["partial"] === true && $r["incomplete_processes"] === 1 && $r["workers"] === 3
        && $r["runner_exit"] === 0 && $r["totals"]["tests"] === 6 ? 0 : 1);' "$out/stdout"
test -z "$(ls -A "$spool")"
expect 0 "$cli" --format=json vendor/bin/phpunit --process-isolation --no-configuration "$fixture"
php -n -r '$j=json_decode(file_get_contents($argv[1])); exit($j->workers === 1 && $j->totals->tests === 1 ? 0 : 1);' "$out/stdout"
echo 'OK: concurrent workers, helper, signal death, cleanup, diff and PHPUnit 9 isolation'

# --children: any command that starts independent PHPUnit runs, here a shell script running two in turn, makes one
# report of every process that ran cases. The command's own exit status is the runner's, and the spool is removed.
suites=../../fixtures/suites.sh
children() {
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        $t = $j["totals"];
        $files = array_map("basename", array_keys($j["files"]));
        sort($files);
        exit($j["workers"] === (int) $argv[2] && $j["runner_exit"] === (int) $argv[3] && !$j["partial"] && $t["tests"] === (int) $argv[4]
            && !$t["invalid_tests"] && array_sum($t["layers_ns"]) === $t["wall_ns"] && $files === array_slice($argv, 5) ? 0 : 1);
    ' "$out/stdout" "$@"
}
expect 0 env TMPDIR="$spool" "$cli" --format=json --children sh "$suites" "$fixture" ../../fixtures/SuiteTest.php
children 2 0 3 ExitTest.php SuiteTest.php
test -z "$(ls -A "$spool")"
expect 7 env TMPDIR="$spool" SUITES_EXIT=7 "$cli" --format=json --children "$suites" ../../fixtures/SuiteTest.php ../../fixtures/SuiteTest.php
children 2 7 4 SuiteTest.php
test -z "$(ls -A "$spool")"
# A PHP orchestrator loads the module too, but only the processes that run cases write a trace.
expect 0 "$cli" --format=json --children php -r 'passthru("vendor/bin/phpunit --no-configuration " . escapeshellarg($argv[1]), $rc); exit($rc);' \
    ../../fixtures/SuiteTest.php
children 1 0 2 SuiteTest.php
expect 2 "$cli" --children
grep -q 'Expected a command after --children' "$out/stderr"
expect 2 "$cli" --children no-such-command
grep -q 'Missing no-such-command' "$out/stderr"
expect 2 "$cli" --children "$fixture"
expect 2 "$cli" --children sh -c 'exit 0'
grep -q 'No test cases observed.*startup\. With --children' "$out/stderr"
echo 'OK: --children profiles the PHPUnit runs of any command'

# --out follows the caller's umask in every command, while the spool stays private.
mode() { php -n -r 'printf("%o", fileperms($argv[1]) & 0777);' "$1"; }
expect 0 sh -c 'umask 027; exec "$@"' sh "$cli" --format=json --out "$out/umask-run.json" vendor/bin/phpunit --no-configuration "$fixture"
test "$(mode "$out/umask-run.json")" = 640
expect 0 sh -c 'umask 027; exec "$@"' sh "$cli" diff --out "$out/umask-diff.json" "$out/reference" "$out/reference"
test "$(mode "$out/umask-diff.json")" = 640
expect 0 sh -c 'umask 027; exec "$@"' sh "$cli" merge --out "$out/umask-merge.json" "$out/reference" "$out/reference"
test "$(mode "$out/umask-merge.json")" = 640
expect 0 sh -c 'umask 077; exec "$@"' sh "$cli" merge --out "$out/umask-private.json" "$out/reference" "$out/reference"
test "$(mode "$out/umask-private.json")" = 600
# While the runner is alive, a permissive umask must not open the scratch directory or its spool.
cat >"$out/spool-mode.php" <<'PHP'
<?php
foreach (glob(sys_get_temp_dir() . '/dawdle-*/spool') as $d) {
    printf("SPOOL:%o:%o\n", fileperms($d) & 0777, fileperms(dirname($d)) & 0777);
}
PHP
expect 2 sh -c 'umask 027; exec "$@"' sh env TMPDIR="$spool" "$cli" "$out/spool-mode.php"
grep -Fxq 'SPOOL:700:700' "$out/stdout"
test -z "$(ls -A "$spool")"

# PHP selection: --php wins over PHP_BINARY, controller and runner share it.
real=$(php -r 'echo PHP_BINARY;')
mkdir "$out/phpbin"
printf '%s\n' '<?php echo "BIN:", PHP_BINARY, "\n"; echo "ACTIVE:", (int) (extension_loaded("dawdle") && getenv("DAWDLE_SPOOL_DIR") === false), "\n";' >"$out/which.php"
cp "$real" "$out/phpbin/php-alt"
alt=$(CDPATH= cd -- "$out/phpbin" && pwd -P)/php-alt
expect 2 env -u PHP_BINARY "$cli" "$out/which.php"
grep -Fxq "BIN:$real" "$out/stdout"
grep -Fxq 'ACTIVE:1' "$out/stdout"
expect 2 env PHP_BINARY="$alt" "$cli" "$out/which.php"
grep -Fxq "BIN:$alt" "$out/stdout"
expect 2 env PHP_BINARY="$real" "$cli" --php "$alt" "$out/which.php"
grep -Fxq "BIN:$alt" "$out/stdout"
expect 2 env PHP_BINARY=/missing/php "$cli" --php=php-alt "$out/which.php"
expect 2 env PATH="$out/phpbin:$PATH" "$cli" --php php-alt "$out/which.php"
grep -Fxq "BIN:$alt" "$out/stdout"
# Without XDG_CACHE_HOME the cache lives in the platform default under HOME.
mkdir "$out/home"
expect 0 env -u XDG_CACHE_HOME HOME="$out/home" "$cli" --build
case $(uname -s) in Darwin) default=Library/Caches ;; *) default=.cache ;; esac
test "$(dirname "$(cat "$out/stdout")")" = "$out/home/$default/dawdle"
# Do not reuse a shared cache, or relax its permissions.
mkdir -p "$out/shared/dawdle"
chmod 0777 "$out/shared/dawdle"
expect 0 env XDG_CACHE_HOME="$out/shared" "$cli" --build
grep -q 'no private cache' "$out/stdout"
test -z "$(ls -A "$out/shared/dawdle")"
# A cache entry is private to the selected binary.
expect 0 env XDG_CACHE_HOME="$out/alt-cache" "$cli" --php "$alt" --build
grep -q 'dawdle/.*\.so$' "$out/stdout"
expect 2 env PHP_BINARY="$alt" "$cli" "$out/which.php" --php "$real"
grep -Fxq "BIN:$alt" "$out/stdout"
# Started by hand with another binary: refuse instead of mixing PHPs.
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
expect 2 "$alt" -n "$root/src/cli.php" --php "$real" "$out/which.php"
grep -q 'must be the PHP that runs Dawdle' "$out/stderr"
# The PHP chosen for Dawdle also runs its subcommands, which take no runner.
expect 0 "$cli" --php "$alt" diff --format=json "$out/reference" "$out/reference"
grep -q '"schema": "dawdle-diff/2"' "$out/stdout"
expect 0 "$cli" --php="$alt" merge --format=json "$out/reference" "$out/reference"
grep -q '"schema": "dawdle/2"' "$out/stdout"
echo 'OK: alternate PHP binary, environment, precedence and cache'
expect 2 "$cli" --php "$out/mark.php" "$out/which.php"
expect 2 "$cli" --php "$out/missing-php" "$out/which.php"
grep -q 'not found or not executable' "$out/stderr"
expect 2 "$cli" --php
expect 2 env PHP_BINARY="$out/missing-php" "$cli" "$out/which.php"

# A cached module that no longer loads is rebuilt, not trusted.
heal="$out/heal-cache"
cached=$(XDG_CACHE_HOME="$heal" "$cli" --build)
test -f "$cached"
printf 'invalid module' >"$cached"
expect 0 env XDG_CACHE_HOME="$heal" "$cli" --build
test "$(cat "$out/stdout")" = "$cached"
php -n -d "extension=$cached" -r 'exit(phpversion("dawdle") === "0.10.0" ? 0 : 1);'

# A project checked out below a vendor directory, such as a package under development, keeps its own call sites.
project=$PWD
nested=$out/vendor/acme/app
mkdir -p "$nested"
printf '%s\n' '<?php' 'final class NestedSiteTest extends PHPUnit\Framework\TestCase' '{' '    public function testSleeps(): void' '    {' \
    '        usleep(20000);' '        self::assertTrue(true);' '    }' '}' >"$nested/NestedSiteTest.php"
(cd "$nested" && "$project/$cli" --format=json --min-ms 0 "$project/vendor/bin/phpunit" --no-configuration \
    --bootstrap "$project/vendor/autoload.php" NestedSiteTest.php) >"$out/nested.json" 2>"$out/stderr" || { cat "$out/stderr" >&2; exit 1; }
php -n -r '
    $j = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $sleeps = array_values(array_filter($j["findings"], fn($f) => $f["kind"] === "sleep"));
    exit(count($sleeps) === 1 && ($sleeps[0]["site"] ?? "") === "NestedSiteTest.php:6" ? 0 : 1);' "$out/nested.json"

# Xdebug/pcov warning only appears when such an extension is really active.
expect 23 "$cli" "$out/error.php"
if php -r 'exit(extension_loaded("xdebug") && !in_array(getenv("XDEBUG_MODE"), ["off"], true) ? 0 : 1);'; then
    grep -q 'Xdebug is active' "$out/stderr"
else
    ! grep -q 'can affect timings' "$out/stderr"
fi

# JSON contract owned by the controller: schema first, then runner measurements.
php -r '$j=json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$k=array_keys($j); exit($k[0]==="schema" && in_array("runner_exit",$k,true) && is_int($j["runner_ns"]) && $j["runner_ns"]>0 && $j["runner_ns"]>=$j["totals"]["wall_ns"] ? 0 : 1);' "$out/reference"
echo 'OK: CLI arguments, build errors, no overwrite, clean JSON, empty and failed runners'
