# Use Dawdle

Dawdle shows **which tests are slow and what they spent time doing**. Did a factory hash 200 passwords? Did every test rerun migrations? Was the slowest database test actually waiting on `sleep()`?

```sh
vendor/bin/dawdle vendor/bin/phpunit
# Or:
vendor/bin/dawdle vendor/bin/pest
# Or, with Laravel:
vendor/bin/dawdle php artisan test

# Add your usual paths and filters at the end:
vendor/bin/dawdle vendor/bin/pest tests/Feature
vendor/bin/dawdle php artisan test --filter Checkout
vendor/bin/dawdle --format=json php artisan test tests/Feature
```

The [terminal summary](report.md#terminal-summary) starts with one problem. The [JSON report](report.md) has all of them. To see what a change did, [compare two runs](diff.md).

With an AI coding agent, paste [the prompt in the README](../README.md#use-it-with-an-ai-coding-agent). Use a local session that can keep test output private.

## Options

```sh
vendor/bin/dawdle --help
vendor/bin/dawdle --php /usr/bin/php8.4 --build
vendor/bin/dawdle --out profile.json --min-ms 5 vendor/bin/phpunit tests/Feature
PHP_BINARY=/usr/bin/php8.4 vendor/bin/dawdle --format=json vendor/bin/pest > run.json
```

Put Dawdle options before the PHP runner. `--help`, `-h` and `--version` are reserved anywhere. Run the executable directly: `php vendor/bin/dawdle` prints a script and exits with 0, but **runs no tests**.

| Option | Behavior |
| --- | --- |
| `--php PATH` | Select the same PHP executable for controller and runner. Overrides the `PHP_BINARY` environment variable, then `php` on `PATH`. Use a binary, not a shell command. |
| `--format human` | Preserve runner output and print a summary (default). |
| `--format json` | One `dawdle/2` document on stdout; runner output goes to stderr. |
| `--out PATH` | Save JSON in a **new** local file under your umask (`umask 077` for a private report). Existing files are never overwritten. |
| `--min-ms N` | Minimum suite-wide exposure per finding, default 10 ms. Zero includes any positive exposure. Does not change collection or totals. A `repeated_reads` finding with 10+ repeats of one SELECT is always reported. |
| `--build` | Compile or check the cached module without starting the suite. |

## GitHub Actions

In GitHub Actions, `setup-php` provides `php-config` and the runner image a C compiler. After `actions/checkout`:

```yaml
- uses: shivammathur/setup-php@v2
  with: { php-version: '8.4' }
- run: composer install --no-interaction --no-progress
- run: vendor/bin/dawdle --out dawdle.json vendor/bin/phpunit
- uses: actions/upload-artifact@v4
  if: always()
  with: { name: dawdle, path: dawdle.json }
```

## Exit status

The runner keeps its exit status. Invalid options, setup errors, empty selections and broken reports after a successful runner exit with **2**. A failed test can still produce JSON. If the runner is killed (CI timeout, OOM killer, Ctrl-C), Dawdle reports the cases completed before the stop and marks the report `partial`. Without any completed case there is no report. When the signal reaches Dawdle too (CI cancellation, Ctrl-C), the report also needs `pcntl` in the PHP running Dawdle. Check `runner_exit`, `partial`, `totals.invalid_tests` and `totals.clipped_tests` before comparing reports.

## Parallel tests

```sh
vendor/bin/dawdle vendor/bin/paratest --processes=4
vendor/bin/dawdle vendor/bin/pest --parallel --processes=4
vendor/bin/dawdle --out shard-1.json php artisan test --parallel
vendor/bin/dawdle vendor/bin/phpunit --process-isolation

# A command that starts several PHPUnit or Pest runs, in turn or at once:
vendor/bin/dawdle --children composer test
vendor/bin/dawdle --children sh scripts/run-suites.sh

# In a final CI job, with a different report from each shard:
vendor/bin/dawdle merge --out suite.json shard-1.json shard-2.json
```

Dawdle counts processes that actually run cases. With `--children`, the command can be anything that starts the test runners (Composer, a shell script, a PHP orchestrator): every PHPUnit or Pest process below it that runs the same PHP adds its cases to one report, and Dawdle keeps the command's exit status. **Case time is summed across workers** and can exceed `runner_ns`, the elapsed time of the outer command. A broken worker trace fails the report. Check the observed case count against the runner, especially with custom launchers. See [worker coverage and isolation](report.md#parallel-runners).

[`merge`](merge.md) runs in PHP alone. It finds the slowest shard by runner time and proposes a file split based on observed case times. The estimate assumes comparable shards and does not predict speedup from parallel workers. The saved `dawdle/2` aggregate works with `diff`.

## When to use another profiler

| Question | Start with |
| --- | --- |
| Which tests took longest? | JUnit timings, Pest `--profile` or a slow-test detector. |
| Which functions called each other, and where exactly did the time go? | Xdebug, Blackfire or SPX for a detailed call graph. |
| Did these tests rebuild the schema, flush an increasingly large identity map or spend time in [flat factory loops or nested cascades](report.md#orm-and-factories)? | Dawdle groups selected calls by test and framework operation, and points you to cases worth investigating. |

Use the tools together: narrow a suite to a few cases with Dawdle, then profile those cases in detail. Run them separately so instrumentation doesn't distort the comparison.
