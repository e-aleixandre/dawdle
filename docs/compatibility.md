# Supported versions and limits

Run **PHPUnit or Pest** with **64-bit PHP CLI 8.2–8.6**. No service, telemetry, test annotations or permanent PHP configuration.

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
- `totals.tests` counts valid observed `TestCase::run` invocations, not declared tests. A suite skipped before `run` (for example in `setUpBeforeClass`) contributes neither tests nor invalid cases. See [report counts](report.md).
- Parallel coverage: ParaTest, Pest 3.8 / 4.7 and Laravel 12 / 13 `--parallel`, and PHPUnit 9.6 / 11.5 / 12.5 `--process-isolation` or `processIsolation="true"` in its XML configuration. CLI processes only, not web SAPIs or worker threads.
- For Artisan, `runner_ns` includes Artisan startup, but only test processes contribute cases. JSON mode adds `--without-tty` so runner output goes to stderr. Without `--parallel`, only the PHP process Artisan starts directly runs cases; if a custom command starts the runner differently, run `vendor/bin/phpunit` or `vendor/bin/pest` directly.
- Fibers are followed one stack per fiber. More than 16 fibers at once suspended inside observed calls, a fiber suspended inside a factory build or flush scan, a stack mismatch, excessive observed nesting, `exit()` inside a test or detected isolated test in serial mode excludes **that case**. The report lists the count and up to ten examples; valid neighbors stay in the totals. Each invocation has an index, not a dataset value.
- SQL counts cover **PDO and `mysqli`** (object and procedural APIs), both in the `pdo` layer. Native `pgsql`, `sqlite3` and other drivers are not counted. `database_drivers` lists the drivers the tests connected with (the PDO DSN's driver name, or `mysqli`; never hosts or credentials). Template matching uses in-memory hashes, so collisions are possible. A repeated SELECT is a lead, not proof of N+1.
- CPU time covers the PHP process with its threads and, apart, the child processes it waited for. The CPU of database and other servers is not visible. See [what it includes](report.md#cpu-time).
- Disable Xdebug, pcov and coverage when measuring. See the [version policy](../SECURITY.md#supported-versions) before trying newer runtimes.
