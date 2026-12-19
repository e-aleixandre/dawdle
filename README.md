<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/dawdle-siesta-logo-dark.svg">
    <img src="docs/assets/dawdle-siesta-logo-light.svg" width="380" alt="Dawdle">
  </picture>
</p>

# Find what's dawdling in your PHP test suite

Dawdle shows **which tests are slow and what they spent time doing**. Did a factory hash 200 passwords? Did every test rerun migrations? Was the slowest database test actually waiting on `sleep()`?

Run **PHPUnit or Pest** with **64-bit PHP CLI 8.2–8.6**. See [compatibility](#compatibility-and-scope) for Linux, Apple Silicon and Laravel’s `php artisan test`. No service, telemetry, test annotations or permanent PHP configuration.

[Examples](https://dawdle.run) · [GitHub](https://github.com/e-aleixandre/dawdle) · [Report fields](docs/report.md) · [MIT](LICENSE)

## First run

Install the development dependency from Packagist **where your tests run**, using Composer 2:

```sh
composer require --dev dawdle/dawdle
vendor/bin/dawdle vendor/bin/phpunit --filter Checkout
# Or:
vendor/bin/dawdle vendor/bin/pest tests/Feature
```

**New in v0.8.0:** `factory_loop` flags cases that build at least 20 independent fixtures below the cascade threshold. Call sites skip generated Symfony cache files and point past Doctrine lazy-ghost getters to the application caller when available. `profiler_in_test` distinguishes DBAL profiling from logging, and `--out` respects your umask. `--children` and password hashing work factors arrived in v0.7.0. `mysqli` support, `database_drivers` and `totals.excluded_by_reason` arrived in v0.6.0. The `dataset_churn` finding for parametrized tests arrived in v0.5.0. PHP Fibers, the `shared_lifecycle` finding and Doctrine and Foundry database resets in `database_reset` arrived in v0.4.0. The [`dawdle/2` report](docs/report.md), with findings aggregated over the whole suite and reports that survive a CI timeout, the OOM killer or Ctrl-C, arrived in v0.3.0. Parallel runners, `php artisan test`, [`dawdle merge`](docs/merge.md) and [`dawdle diff`](docs/diff.md) arrived in v0.2.0.

```sh
vendor/bin/dawdle php artisan test --filter Checkout
vendor/bin/dawdle --format=json php artisan test tests/Feature
```

On the first profiling run, Dawdle compiles [its small C module](ext/) locally and checks that PHP can load it. The private cache is `$XDG_CACHE_HOME/dawdle` if set, otherwise `~/.cache/dawdle` on Linux or `~/Library/Caches/dawdle` on macOS. No permanent PHP configuration or precompiled module downloads.

Profiling requires `cc` and `php-config` matching the CLI. If they're missing:

| Test environment | Toolchain |
| --- | --- |
| Debian / Ubuntu with distro PHP (x86-64 or ARM64) | `apt-get install build-essential php8.4-dev` (substitute your PHP version) |
| macOS Apple Silicon (native ARM64) | Install Xcode Command Line Tools (`xcode-select --install`) and Homebrew PHP (`brew install php`). Use the `php` and `php-config` from the same installation. |
| Official `php:*-cli-alpine` image | `apk add --no-cache $PHPIZE_DEPS` |
| Laravel Sail | `./vendor/bin/sail root-shell`, then `apt-get update && apt-get install -y build-essential php8.4-dev` with the container's PHP minor. Put this in your development image to keep it across rebuilds. |

## Using Dawdle with AI coding agents

Paste this into Claude Code, Codex or Cursor. Use a local session that can keep test output private.

```text
Find what slows down our whole test suite
and fix its biggest cause safely. Ask
before installing Dawdle:
composer require --dev dawdle/dawdle

Profile the suite serially, with our usual
filters, and save the report:
vendor/bin/dawdle --out dawdle.json vendor/bin/phpunit
(or vendor/bin/pest, php artisan test).
Keep all data local.

Require schema dawdle/2 and runner_exit 0.
Check partial, totals.invalid_tests and
totals.clipped_tests. database_drivers
names the databases the tests really
used: never assume one from phpunit.xml
or .env, CI often overrides them. After
totals come
outside (when present: time outside test
cases, such as bootstrap) and excluded,
then findings, ranked by suite time: read
the first ten (jq '.findings[:10]'
dawdle.json, or the top of the file). Each
has a kind, a site, exposed_ns summed over
the suite, cases, files and advice. Start
from the first one, confirm its cause in
the code, and check the advice still fits
our tests before you follow it. Never sum
findings: exposed_ns is time at stake, not
a guaranteed saving.

Time several full runs WITHOUT Dawdle.
Make one change and repeat WITHOUT
profiling. Preserve cases, assertions and
isolation. Report medians and counts
before and after.
```

## Why Dawdle instead of Xdebug / Blackfire?

| Question | Start with |
| --- | --- |
| Which tests took longest? | JUnit timings, Pest `--profile` or a slow-test detector. |
| Which functions called each other, and where exactly did the time go? | Xdebug, Blackfire or SPX for a detailed call graph. |
| Did these tests rebuild the schema, flush an increasingly large identity map or spend time in [flat factory loops or nested cascades](docs/report.md#orm-and-factories)? | Dawdle groups selected calls by test and framework operation, and points you to cases worth investigating. |

Use the tools together: narrow a suite to a few cases with Dawdle, then profile those cases in detail. Run them separately so instrumentation doesn't distort the comparison.

## A real run

The repository's Laravel integration test (`tests/integration/LaravelSuiteTest.php`, 7 cases, PHP 8.2.26) run with `--min-ms 0` from `tests/projects/modern`, which is why paths start with `../../`. Terminal output after the PHPUnit lines:

```text
Dawdle | 7 cases | 0.540 s in cases | 0.621 s runner | exit 0
Database drivers: sqlite
  eloquent              0.181 s  33.5%
  factory               0.115 s  21.2%
  pdo                   0.098 s  18.1%
  autoload              0.084 s  15.5%
  connection            0.032 s   5.9%
Slowest tests:
     0.127 s  ../../integration/LaravelSuiteTest.php::testFixtureCount (#4)
     0.115 s  ../../integration/LaravelSuiteTest.php::testFixtureFirstCase (#5)
     0.111 s  ../../integration/LaravelSuiteTest.php::testFixtureThirdCase (#7)
Investigate (time at stake across the suite; findings overlap, not savings):
  repeated_fixture_world         0.442 s  81.8%  4 cases in 1 file
    in ../../integration/LaravelSuiteTest.php; e.g. ../../integration/LaravelSuiteTest.php::testFixtureCount (#4)
    Several cases build the same setup. If they only read it, seed it once: with RefreshDatabase, protected bool $seed = true seeds during the one-time migration.
  hotspot autoload               0.084 s  15.5%  1 file
    top file ../../integration/LaravelSuiteTest.php (0.084 s across its 7 case(s))
    No specific cause found. Classes load and compile during the cases. Optimize the autoloader (composer dump-autoload --classmap-authoritative); OPcache only helps a CLI run with opcache.file_cache.
  over_booted_test               0.004 s   0.8%  1 case in 1 file
    e.g. ../../integration/LaravelSuiteTest.php::testBootOnly (#1)
    These tests boot the application or reset the database, but run no SQL, request or process. If they need no container, extend PHPUnit\Framework\TestCase instead of Tests\TestCase.
  hotspot filesystem_scan        0.001 s   0.2%  7 cases in 1 file
    at ../../integration/LaravelSuiteTest.php:50 in orchestra/testbench-core (via orchestra/sidekick); e.g. ../../integration/LaravelSuiteTest.php::testBootOnly (#1)
    Directories are scanned here. Build the file list once per suite instead of per test.
  destructive_db_reset (setup)     0.000 s   0.1%  4 cases in 1 file
    at ../../integration/LaravelSuiteTest.php:54 in laravel/framework; e.g. ../../integration/LaravelSuiteTest.php::testFixtureCount (#4)
    Tests rebuild or truncate tables. RefreshDatabase migrates once per process and rolls back a transaction after each test; DatabaseMigrations, DatabaseTruncation and schema changes in setUp() redo the work every test.
```

The first block is **where the time went**: layers count time once and sum to the case time. The second is **what to investigate**, aggregated over the suite: here, four cases rebuild the same setup. Layers that no finding explains rank by that unexplained time, named with the file to start from. Findings overlap and are **not promised savings**. Try one change, then compare unprofiled runs with the same cases, assertions and isolation guarantees.

[Measured overhead](https://github.com/e-aleixandre/dawdle/blob/main/bench/README.md) with a warm cache averaged +6.95% on Laravel.io and +14.77% on Spatie Activitylog. It reached +96.38% on 1,500 very short synthetic cases, where the analysis after the run dominates. These are measurements of specific builds and workloads, not a timing guarantee.

## CLI and CI

```sh
vendor/bin/dawdle --help
vendor/bin/dawdle --php /usr/bin/php8.4 --build
vendor/bin/dawdle --out profile.json --min-ms 5 vendor/bin/phpunit tests/Feature
PHP_BINARY=/usr/bin/php8.4 vendor/bin/dawdle --format=json vendor/bin/pest > run.json
```

Put Dawdle options before the PHP runner. `--help`, `-h` and `--version` are reserved anywhere. Run the executable directly, not through `php bin/dawdle`.

| Option | Behavior |
| --- | --- |
| `--php PATH` | Select the same PHP executable for controller and runner. Overrides the `PHP_BINARY` environment variable, then `php` on `PATH`. Use a binary, not a shell command. |
| `--format human` | Preserve runner output and print a summary (default). |
| `--format json` | One `dawdle/2` document on stdout; runner output goes to stderr. |
| `--out PATH` | Save JSON in a **new** local file under your umask (`umask 077` for a private report). Existing files are never overwritten. |
| `--min-ms N` | Minimum suite-wide exposure per finding, default 10 ms. Zero includes any positive exposure. Does not change collection or totals. A `repeated_reads` finding with 10+ identical SELECTs is always reported. |
| `--build` | Compile or check the cached module without starting the suite. |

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

The runner keeps its exit status. Invalid options, setup errors, empty selections and broken reports after a successful runner exit with **2**. A failed test can still produce JSON. If the runner is killed (CI timeout, OOM killer, Ctrl-C), Dawdle still reports the cases completed before the stop and marks the report `partial`. Check `runner_exit`, `partial`, `totals.invalid_tests` and `totals.clipped_tests` before comparing reports.

### Parallel runners and CI shards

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

Dawdle counts processes that actually run cases. With `--children`, the command can be anything that starts the test runners (Composer, a shell script, a PHP orchestrator): every PHPUnit or Pest process below it that runs the same PHP adds its cases to one report, and Dawdle keeps the command's exit status. **Case time is summed across workers** and can exceed `runner_ns`, the elapsed time of the outer command. A broken worker trace fails the report. Check the observed case count against the runner, especially with custom launchers. See [worker coverage and isolation](docs/report.md#parallel-runners).

[`merge`](docs/merge.md) runs in PHP alone. It finds the slowest shard by runner time and proposes a file split based on observed case times. The estimate assumes comparable shards and does not predict speedup from parallel workers. The saved `dawdle/2` aggregate works with `diff`.

### Compare two runs

Save a report on each revision with the same PHP version, working directory, test selection and `--min-ms` threshold. Use a fresh path for each run:

```sh
vendor/bin/dawdle --out base.json vendor/bin/phpunit tests/Feature
# Apply the change, then run the same tests.
vendor/bin/dawdle --out head.json vendor/bin/phpunit tests/Feature
vendor/bin/dawdle diff base.json head.json
vendor/bin/dawdle diff --format=json --fail-on-regression base.json head.json
```

`diff` reads two local `dawdle/2` files in PHP. It needs **no compiler, `php-config` or `dawdle.so`**. Check warnings first: different selections or partial reports can look like speedups. Verify timing changes with repeated runs without the profiler.

The diff lists finding changes by kind and location, with their suite-wide exposure and case counts. A finding missing on one side was below that report's `--min-ms` or not observed, so use the same threshold. It does not compare call counts or factory classes; open the [original reports](docs/report.md#findings) for those. Findings alone never fail CI.

With `--fail-on-regression` and the default thresholds, exit **1** means total case time grew by **more than 15% and at least 100 ms**, or SQL operations grew by **more than 10% and at least 20**. From zero, only the minimum applies. Invalid inputs or options exit **2**. See [thresholds, finding matching and `dawdle-diff/2`](docs/diff.md).

## Compatibility and scope

| Component | Configurations and verification |
| --- | --- |
| Linux x86-64 | PHP CLI 8.2, 8.3, 8.4, 8.5 (NTS) and 8.6 (official ZTS CLI, main thread only) |
| Linux ARM64 (`aarch64`) | Verified in native CI with PHP 8.4. |
| macOS Apple Silicon (`arm64`) | Verified in native CI on macOS 15 with Homebrew PHP 8.4. No Intel or Rosetta support. |
| `php artisan test` | Tested in serial and parallel modes with Laravel 12 and 13, Collision 8.9, ParaTest 7, Symfony Process 7.4 and PHPUnit 11.5 / 12.5 or Pest 3.8 / 4.7. |
| Test runners | PHPUnit 9.6, 11.5 and 12.5, Pest 3.8 and 4.7 in CI. A weekly CI run also takes the newest stable releases (PHPUnit 13 and Pest 5 at the time of writing). |
| Frameworks | Laravel 12 and 13 / Eloquent; Symfony 6.4 and 7.4 with Doctrine ORM 2.20, or ORM 3.8 / DBAL 4.6 with native lazy objects on PHP 8.4+; CakePHP 5.4. CI fails if any observed hook stops firing on these fixtures. |
| Other integrations | PDO, `mysqli`, Mockery, Prophecy, Faker, Foundry, Alice, Data Fixtures, password hashing, explicit waits, garbage collection and autoloading |

- `runner_ns` includes startup, bootstrap and suite work. Case time covers `TestCase::run` including setup and teardown. Providers, class setup and `beforeAll` can run outside cases; the report's `outside` block shows what was observed there. Unobserved code belongs to its nearest observed parent.
- `totals.tests` counts valid observed `TestCase::run` invocations, not declared tests. A suite skipped before `run` (for example in `setUpBeforeClass`) contributes neither tests nor invalid cases. See [report counts](docs/report.md).
- Parallel coverage: ParaTest, Pest 3.8 / 4.7 and Laravel 12 / 13 `--parallel`, and PHPUnit 9.6 / 11.5 / 12.5 `--process-isolation` or `processIsolation="true"` in its XML configuration. CLI processes only, not web SAPIs or worker threads.
- For Artisan, `runner_ns` includes Artisan startup, but only test processes contribute cases. JSON mode adds `--without-tty` so runner output goes to stderr. Without `--parallel`, only the PHP process Artisan starts directly runs cases; if a custom command starts the runner differently, run `vendor/bin/phpunit` or `vendor/bin/pest` directly.
- Fibers are followed one stack per fiber. More than 16 fibers at once suspended inside observed calls, a fiber suspended inside a factory build or flush scan, a stack mismatch, excessive observed nesting, `exit()` inside a test or detected isolated test in serial mode excludes **that case**. The report lists the count and up to ten examples; valid neighbors stay in the totals. Each invocation has an index, not a dataset value.
- SQL counts cover **PDO and `mysqli`** (object and procedural APIs), both in the `pdo` layer. Native `pgsql`, `sqlite3` and other drivers are not counted. `database_drivers` lists the drivers the tests connected with (the PDO DSN's driver name, or `mysqli`; never hosts or credentials). Template matching uses in-memory hashes, so collisions are possible. A repeated SELECT is a lead, not proof of N+1.
- Disable Xdebug, pcov and coverage when measuring. See the [version policy](SECURITY.md#supported-versions) before trying newer runtimes.

## Local by design

Dawdle makes **no network requests**. Measurements go to a private temporary directory, one trace per test process, written as each case ends. A temporary `.ini` loads the extension in Artisan and worker processes; the serial runner's own children start without it. Dawdle removes the temporary files on normal and error returns. Reports omit SQL, SQL hashes, parameters, passwords, dataset values and environment contents. Paths, class or method names and Pest descriptions encoded as methods can still be sensitive. Review reports before sharing. Your test process is not sandboxed; its own output, network traffic and side effects are unchanged.

## Build and troubleshooting

- Compare `php -v` and `php-config --vernum`. Set `PHP_CONFIG=/path/to/php-config` to override detection. `CC` accepts one compiler executable, not shell flags.
- On Apple Silicon, check `uname -m` and `php -r 'echo php_uname("m");'` for `arm64`. If Laravel Herd lacks matching development headers, use a Homebrew CLI compatible with your app: `vendor/bin/dawdle --php "$(brew --prefix php)/bin/php" --build`. Use the same `--php` when running tests. On Windows or Intel Macs use a Linux test container.
- Use a private, executable cache directory. If no private cache is available, Dawdle builds in a temporary directory for the run. On `noexec` mounts choose another `XDG_CACHE_HOME` or `TMPDIR`.
- For a manual build, copy `ext/` and run `phpize && ./configure --enable-dawdle && make`. Set `DAWDLE_SO=/absolute/path/to/modules/dawdle.so` only for a trusted module built for this PHP ABI. No `make install` is needed. This is a Composer library, not a PIE package or PHAR.
- To uninstall, remove the development dependency, then optionally delete Dawdle's cache directory.

[Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md) · [MIT license](LICENSE)
