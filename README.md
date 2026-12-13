<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/dawdle-siesta-logo-dark.svg">
    <img src="docs/assets/dawdle-siesta-logo-light.svg" width="380" alt="Dawdle">
  </picture>
</p>

# Find what's dawdling in your PHP test suite

Dawdle shows **which tests are slow and what they spent time doing**. Did a factory hash 200 passwords? Did every test rerun migrations? Was the slowest database test actually waiting on `sleep()`?

Run **serial PHPUnit or Pest** on **Linux, 64-bit PHP CLI 8.2–8.6**. On macOS or Windows, run inside your Linux test container. No service, telemetry, test annotations or permanent PHP configuration.

[Examples](https://dawdle.run) · [GitHub](https://github.com/e-aleixandre/dawdle) · [Report fields](docs/report.md) · [MIT](LICENSE)

## First run

On first use, Dawdle compiles [one C file](ext/dawdle.c) (about 830 lines) with your compiler and PHP headers. It checks the module, caches it in `~/.cache/dawdle` or `$XDG_CACHE_HOME/dawdle`, and loads it for the test process with `-d extension=…`. No `php.ini` edits. Composer installation itself does not compile or download a binary.

Install **inside the environment running your tests**, with Composer 2. To install v0.1.0 directly from GitHub, configure the VCS repository first:

```sh
composer config repositories.dawdle vcs https://github.com/e-aleixandre/dawdle
composer require --dev dawdle/dawdle:0.1.0
vendor/bin/dawdle vendor/bin/phpunit --filter Checkout
# Or:
vendor/bin/dawdle vendor/bin/pest tests/Feature
```

For projects using a Composer repository that provides stable versions, use `composer require --dev dawdle/dawdle` instead. To run directly from a source checkout, use its `bin/dawdle` in place of `vendor/bin/dawdle`.

You need `cc` and `php-config` matching the CLI. If they're missing:

| Test environment | Toolchain |
| --- | --- |
| Debian / Ubuntu with distro PHP | `apt-get install build-essential php8.4-dev` (substitute your PHP version) |
| Official `php:*-cli-alpine` image | `apk add --no-cache $PHPIZE_DEPS` |
| Laravel Sail | `./vendor/bin/sail root-shell`, then `apt-get update && apt-get install -y build-essential php8.4-dev` with the container's PHP minor. Put this in your development image to keep it across rebuilds. |

## Why Dawdle instead of Xdebug / Blackfire?

| Question | Start with |
| --- | --- |
| Which tests took longest? | JUnit timings, Pest `--profile` or a slow-test detector. |
| Which functions called each other, and where exactly did the time go? | Xdebug, Blackfire or SPX for a detailed call graph. |
| Did these tests rebuild the schema, flush an increasingly large identity map or repeatedly read the same SQL template inside factories? | Dawdle groups selected calls by test and framework operation, and points you to cases worth investigating. |

Use the tools together: narrow a suite to a few cases with Dawdle, then profile those cases in detail. Run them separately so instrumentation doesn't distort the comparison.

## A real run

[Laravel.io](https://github.com/laravelio/laravel.io/tree/d523b64e153fb3cb08760c6b4cd16ff006f45e0b), PHP 8.2, Pest, SQLite. The [integration + HTTP selection](https://github.com/e-aleixandre/dawdle/blob/main/bench/README.md#method) passed 77 tests and 154 assertions. Terminal excerpt:

```text
Dawdle | 77 cases | 17.783 s in cases | 17.964 s runner | exit 0
  laravel_app           6.050 s  34.0%
  database_reset        4.770 s  26.8%
  pdo                   3.206 s  18.0%
  hasher                2.339 s  13.2%
  connection            0.476 s   2.7%
Slowest tests:
     0.426 s  tests/Feature/BlockUsersTest.php::__pest_evaluable_cannot_block_user_when_not_logged_in (#1)
     0.320 s  tests/Integration/Jobs/UnblockUserTest.php::__pest_evaluable_it_can_unblock_a_user (#38)
     0.317 s  tests/Integration/Rules/PasscheckRuleTest.php::__pest_evaluable_it_passes_when_the_password_is_correct (#75)
Investigate (overlapping exposure, not savings):
  laravel_boot 0.179 s  tests/Feature/BlockUsersTest.php::__pest_evaluable_cannot_block_user_when_not_logged_in
    Compare application refresh and provider boot, not only the test body.
  database_reset 0.137 s  tests/Feature/BlockUsersTest.php::__pest_evaluable_cannot_block_user_when_not_logged_in
    Check migration frequency. Verify rollback and isolation before reusing a schema.
```

Database resets alone accounted for **4.770 s**. Before looking for slow application queries, check how often the test harness migrates the schema. Layers count time once; signals can overlap and are **not promised savings**. Try one change, then compare unprofiled runs with the same cases, assertions and isolation guarantees.

[Measured overhead](https://github.com/e-aleixandre/dawdle/blob/main/bench/README.md) with a warm cache averaged +5.92% on Laravel.io and +7.75% on Spatie Activitylog. It reached +35.14% on 1,500 very short synthetic cases. These are measurements of specific builds and workloads, not a timing guarantee.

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
| `--format json` | One `dawdle/1` document on stdout; runner output goes to stderr. |
| `--out PATH` | Save JSON in a **new** local file. Existing files are never overwritten. |
| `--min-ms N` | Inclusive signal threshold, default 10 ms. Zero includes any positive exposure. Does not change collection or totals. |
| `--build` | Compile or check the cached module without starting the suite. |

The runner keeps its exit status. Invalid options, setup errors, empty selections and broken reports after a successful runner exit with **2**. A failed test can still produce JSON. Check `runner_exit`, `totals.invalid_tests` and `totals.clipped_tests` before comparing reports.

## Compatibility and scope

| Component | Tested configurations |
| --- | --- |
| Runtime | Linux x86-64, PHP CLI 8.2, 8.3, 8.4, 8.5 (NTS) and 8.6 (official ZTS CLI, main thread only) |
| Test runners | PHPUnit 9.6 and 11.5, Pest 3.8 in CI; PHPUnit 10.5 and Pest 2.30 in the Laravel.io example |
| Frameworks | Laravel 12 / Eloquent, Symfony 6.4 / Doctrine ORM 2.20, CakePHP 5.4. The example uses Laravel 10. |
| Other integrations | PDO, Mockery, Prophecy, Faker, Foundry, Alice, Data Fixtures, password hashing, explicit waits, garbage collection and autoloading |

- `runner_ns` includes startup, bootstrap and suite work. Case time covers `TestCase::run` including setup and teardown. Providers, class setup and `beforeAll` can run outside cases. Unobserved code belongs to its nearest observed parent.
- Only the serial runner is measured. Use the PHP entry point directly instead of ParaTest, `--parallel`, `php artisan test` or process isolation. No web SAPIs or worker threads.
- A Fiber switch, stack mismatch, excessive observed nesting or detected isolated test excludes **that case**. The report lists the count and up to ten examples; valid neighbors stay in the totals. Each invocation has an index, not a dataset value.
- SQL counts are **PDO only**. Native `mysqli`, `pgsql`, `sqlite3` and other drivers are not counted. Template matching uses in-memory hashes, so collisions are possible. A repeated SELECT is a lead, not proof of N+1.
- Disable Xdebug, pcov and coverage when measuring. See the [version policy](SECURITY.md#supported-versions) before trying newer runtimes.

## Local by design

Dawdle makes **no network requests**. The extension streams measurements through an anonymous pipe. There is no raw trace file. Reports omit SQL, SQL hashes, parameters, passwords, dataset values and environment contents. Paths, class or method names and Pest descriptions encoded as methods can still be sensitive. Review reports before sharing. Your test process is not sandboxed; its own output, network traffic and side effects are unchanged.

## Build and troubleshooting

- Compare `php -v` and `php-config --vernum`. Set `PHP_CONFIG=/path/to/php-config` to override detection. `CC` accepts one compiler executable, not shell flags.
- Use a private, executable cache directory. If no private cache is available, Dawdle builds in a temporary directory for the run. On `noexec` mounts choose another `XDG_CACHE_HOME` or `TMPDIR`.
- For a manual build, copy `ext/` and run `phpize && ./configure --enable-dawdle && make`. Set `DAWDLE_SO=/absolute/path/to/modules/dawdle.so` only for a trusted module built for this PHP ABI. No `make install` is needed. This is a Composer library, not a PIE package or PHAR.
- To uninstall, remove the development dependency and any VCS repository entry you added, then optionally delete Dawdle's cache directory.

[Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md) · [MIT license](LICENSE)
