#!/bin/sh
# Runs that stop early. Run inside the ORM Composer project.
set -eu
out=$1
cli=vendor/bin/dawdle
fixtures=../../fixtures
run() {
    want=$1; shift
    rc=0
    "$@" >"$out/stdout" 2>"$out/stderr" || rc=$?
    if [ "$rc" != "$want" ]; then
        cat "$out/stderr" "$out/stdout" >&2
        echo "Expected exit $want, got $rc: $*" >&2
        exit 1
    fi
}
# The cases before the stop are kept, the stopped process is counted, and nothing else is.
partial() {
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        $t = $j->totals;
        $methods = array_column($j->slowest, "method");
        sort($methods);
        exit($j->partial === true && $j->incomplete_processes === 1 && $j->runner_exit === (int) $argv[2]
            && $t->tests === 2 && !$t->invalid_tests && $methods === ["testFirst", "testSecond"]
            && array_sum((array) $t->layers_ns) === $t->wall_ns ? 0 : 1);' "$out/stdout" "$1" || {
        cat "$out/stderr" "$out/stdout" >&2
        echo "Unexpected partial report" >&2
        exit 1
    }
    grep -q 'partial report; 1 test process(es) stopped' "$out/stderr"
}
stop="vendor/bin/phpunit --no-configuration $fixtures/StopTest.php"

# The runner kills itself: SIGKILL as the OOM killer sends it, SIGTERM as a CI timeout does.
for signal in 9 15; do
    run "$signal" env STOP_SIGNAL=$signal "$cli" --format=json --min-ms 0 $stop
    partial "$signal"
done
run 9 env STOP_SIGNAL=9 "$cli" $stop
grep -q '^WARNING: partial report; 1 test process(es) stopped before finishing' "$out/stdout"
grep -q '^Dawdle | 2 cases |' "$out/stdout"

# A CI cancellation signals the whole process group, controller included.
if php -n -r 'if (!extension_loaded("pcntl") && function_exists("dl")) @dl("pcntl." . PHP_SHLIB_SUFFIX); exit(function_exists("pcntl_signal") ? 0 : 1);'; then
    rm -f "$out/ready"
    STOP_READY="$out/ready" "$cli" --format=json --min-ms 0 $stop >"$out/stdout" 2>"$out/stderr" &
    controller=$!
    tries=0
    while [ ! -s "$out/ready" ]; do
        tries=$((tries + 1))
        test "$tries" -lt 300 || { kill "$controller"; cat "$out/stderr" >&2; exit 1; }
        sleep 0.1
    done
    runner=$(cat "$out/ready")
    # As a group signal does. The controller forwards its own at once, so the runner may already be gone.
    kill -TERM "$controller"
    kill -TERM "$runner" 2>/dev/null || true
    rc=0
    wait "$controller" || rc=$?
    test "$rc" = 15 || { cat "$out/stderr" >&2; echo "Expected exit 15, got $rc" >&2; exit 1; }
    partial 15

    # A signal sent only to the controller is forwarded to the runner.
    rm -f "$out/ready"
    STOP_READY="$out/ready" "$cli" --format=json --min-ms 0 $stop >"$out/stdout" 2>"$out/stderr" &
    controller=$!
    tries=0
    while [ ! -s "$out/ready" ]; do
        tries=$((tries + 1))
        test "$tries" -lt 300 || { kill "$controller"; cat "$out/stderr" >&2; exit 1; }
        sleep 0.1
    done
    kill -TERM "$controller"
    rc=0
    wait "$controller" || rc=$?
    test "$rc" = 15 || { cat "$out/stderr" >&2; echo "Expected exit 15, got $rc" >&2; exit 1; }
    partial 15

    # An isolation parent stopped while a child runs a case: only that child stopped inside a case.
    rm -f "$out/ready"
    STOP_READY="$out/ready" "$cli" --format=json --min-ms 0 $stop --process-isolation >"$out/stdout" 2>"$out/stderr" &
    controller=$!
    tries=0
    while [ ! -s "$out/ready" ]; do
        tries=$((tries + 1))
        test "$tries" -lt 300 || { kill "$controller"; cat "$out/stderr" >&2; exit 1; }
        sleep 0.1
    done
    child=$(cat "$out/ready")
    kill -TERM "$controller"
    rc=0
    wait "$controller" || rc=$?
    kill -TERM "$child" 2>/dev/null || true
    test "$rc" = 15 || { cat "$out/stderr" >&2; echo "Expected exit 15, got $rc" >&2; exit 1; }
    partial 15
else
    echo 'SKIP: the controller PHP has no pcntl; process group interruption not tested' >&2
fi

# Nothing completed before the stop: a clear error and no JSON.
run 9 env STOP_SIGNAL=9 "$cli" --format=json $stop --filter testStops
test ! -s "$out/stdout"
grep -q 'The runner stopped before completing a test case' "$out/stderr"

# exit() inside a test ends the process early: the cases after it never ran, so the report is partial.
# PHPUnit 9 keeps the exit status of exit(0); PHPUnit 12 reports the premature end with 2.
runner_exit=0
vendor/bin/phpunit --no-configuration $fixtures/AbortTest.php >/dev/null 2>&1 || runner_exit=$?
run 2 "$cli" --format=json vendor/bin/phpunit --no-configuration $fixtures/AbortTest.php
grep -q 'partial report; 1 test process(es) stopped' "$out/stderr"
php -n -r '
    $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
    $x = $j->excluded;
    exit($j->partial && $j->incomplete_processes === 1 && $j->runner_exit === (int) $argv[2] && $j->totals->tests === 1 && $j->totals->invalid_tests === 1 && $j->slowest[0]->method === "testCompletes"
        && count($x) === 1 && $x[0]->method === "testExits" && $x[0]->reason === "aborted" ? 0 : 1);' "$out/stdout" "$runner_exit"

# A forked child that outlives the runner holds the trace descriptor, not Dawdle.
if php -r 'exit(function_exists("pcntl_fork") ? 0 : 1);'; then
    started=$(date +%s)
    run 0 "$cli" --format=json vendor/bin/phpunit --no-configuration $fixtures/DaemonTest.php
    test $(($(date +%s) - started)) -lt 4
    php -n -r '
        $j = json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR);
        exit(!$j->partial && $j->totals->tests === 1 && $j->runner_ns < 4e9 ? 0 : 1);' "$out/stdout"
else
    echo 'SKIP: the runner PHP has no pcntl_fork; daemon test not run' >&2
fi
echo 'OK: partial reports after SIGKILL, SIGTERM and group interruption; exit() and forked daemons'
