# Changelog

## [Unreleased]

- Analyze traces about 30% faster after the runner exits (about 15 µs less per case): suite totals are folded from the per-file metrics once instead of adding every case twice, and trace numbers are validated one record at a time.
- `growing_managed_set` and `heavy_identity_map` time the whole flush scan, including the scan's own loop and the inserts it computes (`scan_other`), not only the visited entities, so a growing unit of work no longer leaves a "No specific cause found" `scan_other` hotspot beside it. Rebuild any manually supplied `DAWDLE_SO`.
- Boot advice follows what the boot repeats. Laravel: the new `ConfigReload` and `RouteReload` events count config and routes loaded from their files again after a process's first bootstrap, and the `laravel_app` hotspot recommends `WithCachedConfig` or `WithCachedRoutes` only for what reloads, otherwise the service providers. Symfony: the new `BuildContainer` event counts containers the kernel built (`Kernel::buildContainer`, no longer part of `Compile`); the `kernel` hotspot recommends `cache:warmup` for a single build (a cold cache) and, for repeated builds, what invalidates the cache (debug mode and tracked files, a changing `kernel.cache_dir` or environment, tools that write or rewrite tracked files).
- Directory scans a framework makes on its own while it boots (Laravel config loading and command discovery, Testbench, a Symfony container build) count as boot time in `laravel_app` or `kernel` instead of a `filesystem_scan` hotspot located at the line that boots the application; scans from application code, including a service provider's, keep their site.
- `destructive_db_reset` sums `ddl_ops` and `truncate_ops` across its cases, and a `setup` reset with `CREATE`, `ALTER` or `DROP` is advised to create the schema once and roll back only data, never a transaction or `dama/doctrine-test-bundle` in place of those statements, which MySQL and MariaDB commit at; truncation alone keeps the transaction recipe.
- `dawdle merge` rejects a shard whose `outside` block is unbalanced (layers or phases not summing to its `wall_ns`) or whose slowest-wait site and packages are not text, as it already does for files.

## [0.3.0] - 2026-12-14

- **Breaking: `dawdle/2` replaces `dawdle/1`.** The report has two levels: where the time went (`totals`, layers, `files`, `outside`, plus a new top-level `frameworks`) and what to investigate (`findings`, replacing `signals`). `merge` and `diff` read `dawdle/2` only; `diff` writes `dawdle-diff/2`.
- Findings are aggregated over the whole suite by kind and location, weighed by the exposure of every contributing case with no per-case threshold, with `cases`, `files`, up to three `examples`, `framework` and `advice`. `--min-ms` is now the minimum suite-wide exposure of a finding. A `repeated_reads` finding with 10 or more identical SELECTs is always reported.
- Locate findings by `site` (`file:line` of the first application frame) and `packages` (Composer packages between the call and that frame, innermost first; names only, never vendor paths). `first_site` and `recommendation` are now `site` and `advice`.
- Advice follows the framework the finding's cases use: Laravel, Symfony / Doctrine / Foundry or generic.
- Add `hotspot` findings: located boundary and process calls without a diagnosis, and layers holding at least 10% of case time that findings explain less than half of, with `top_files` and "No specific cause found." advice.
- Rename `sql_lock_or_stall` to `slow_sql`. Merge `request_repeated_reads`, `body_repeated_reads` and `factory_repeated_reads` into `repeated_reads` with `scope`, and `hashing` and `factory_hash` into `password_hashing` with `scope`. Merge `gc` into `gc_thrashing`.
- Remove findings that only repeated a layer already in `totals.layers_ns`: `kernel`, `eloquent`, `faker`, `mockery`, `prophecy`, `cake_orm`, `cake_fixtures`, `fixtures`, `factory`, `laravel_boot` and `database_reset`; and `repeated_sql`. `wait_or_spawn`, `redis`, `crypto_kdf`, `mailer`, `blade`, `bus` and `filesystem_scan` become `hotspot` findings.
- `memory_retention` names `retained_over` (`case` or `file`) in its examples instead of `scope`.
- `dawdle diff` compares findings by kind and location with no top-10 truncation, and also compares their case counts. `dawdle merge` re-aggregates findings across shards (`files` counts a file split across shards once per shard), recomputes layer hotspots from the merged totals, applies the highest `min_ms` and sums `outside` across shards. Its terminal summary ends with the findings.
- A test that calls `exit()` (or hits a fatal error) now also marks the report `partial`, because the process stopped early; Dawdle exits 2 when the runner exited 0.
- Findings rank by the time each adds to the others: a layer hotspot by the part of its layer no finding explains, a finding with `nested_sleep_ns` (a job, a setup) after the sleep it contains. Terminal summary: Level 1, then the first six findings with weight, cases, files, place and advice, and the heaviest `repeated_reads` with 10 or more identical SELECTs.
- `repeated_reads` in a request or test body weighs the PDO time of the repeated SELECTs only, not every statement in that scope. `repeated_fixture_world` reports the sleep inside the setup (`nested_sleep_ns`) and its `processes`; with one process per case it advises a cheaper setup instead of building it once.
- Schema work is classified as such. Statements and child processes run by a Laravel reset (migrations, `migrate:fresh`, a schema dump loaded with the database client) count in the `database_reset` layer, not `pdo` or `process`, and its hotspot counts the `migrate:fresh` rebuilds. Manual DDL, truncation and the statements of a Laravel reset are never `slow_sql` stalls nor part of `max_sql_op_ns`, and `destructive_db_reset` gains `scope`: `body` for schema changes made by the code under test, `setup` for resets in `setUp()` or `tearDown()`.
- Advice checks what the run shows before suggesting a change: no `dama/doctrine-test-bundle` recipe when the statements already went through it, `cache:warmup` only when the container compiled during the cases (and then the hint to find what invalidates it), `WithCachedConfig`/`WithCachedRoutes` for Laravel boot time, and no blanket `Bus::fake()` or compiled-view-cache claim; the Symfony mailer recipe allows for a null transport already in place.
- The JSON report is indented, and its outcome, `totals` and `findings` come before `outside`, `slowest`, `excluded` and `files`, so agents and line-based tools reach the findings first. `dawdle merge` puts `pipeline` after the findings and `dawdle diff` puts `findings` before `files`.
- `dawdle diff` leaves layer hotspots out of finding changes (their layers already compare in `layers_ns`); `dawdle diff` and `dawdle merge` replace control characters from report text in the terminal.
- Keep the report when the runner is killed. Every test process writes its cases to a private trace as they end, so a CI timeout (`SIGTERM`), the OOM killer (`SIGKILL`) or Ctrl-C leaves a report of the completed cases, marked with the additive `partial` and `incomplete_processes` fields, a terminal warning and a non-zero exit. A worker dying under a green coordinator no longer discards the other workers' cases.
- Serial runs, including `php artisan test`, use the same private spool as parallel runs instead of a pipe. A forked child that outlives the runner no longer delays Dawdle or inflates `runner_ns`, and serial Artisan no longer depends on how Collision spells the runner command.
- Exclude a case that calls `exit()` (or hits a fatal error) as `aborted` instead of counting it as valid; the report is also `partial`.
- Past 4,096 distinct SQL statements in one case, keep counting without slowing down: the per-case table no longer scans every slot for each new statement.
- Profile the children when the PHPUnit configuration sets `processIsolation="true"`, without the CLI flag. A run whose cases were all excluded still writes its report but exits non-zero, and a per-test isolation exclusion now points to `--process-isolation` instead of suggesting to disable isolation.
- Add an `outside` block to the report: observed work outside `TestCase::run` (bootstrap, class-level hooks, shutdown) by position, layer and event, with process spawns and the caller of the slowest wait. The terminal summarizes it when material.
- Recognize library retry back-off between outbound HTTP attempts: `outbound_http` gains `retry_sleeps`, `retry_sleep_ns` and `multi_wait_ns`, and `sleep.pattern` gains `http_retry` when no child process is involved. Boundary calls report `nested_sleep_ns`, and advice points to the failing request before faking a wrapper such as the bus.
- Detect `repeated_fixture_world` across worker and isolated processes, with a `processes` count.
- Recognize PHPUnit 13's process isolation runner: the waiting parent no longer counts an isolated case a second time.
- CI also runs the integration suite on PHPUnit 12.5, Pest 4.7, Laravel 13, Symfony 7.4 and Doctrine ORM 3.8 / DBAL 4.6 (native lazy objects on PHP 8.4+), and weekly on the newest stable releases. It fails when any observed hook group stops firing on the fixtures, which now also cover Twig, Symfony Validator, Serializer, Messenger and container factories, Doctrine change-set recomputation, convention-named fixtures and CakePHP fixture strategies.
- `dawdle diff` compares `outside_ns` when both reports have it. Rebuild any manually supplied `DAWDLE_SO`: the native trace records changed.
- Point findings at the work that takes the time. `sleep` and `lazy_loading` name the application line with the most time in each case, not the first call. SQL sites skip application classes that implement a DBAL driver, connection or statement, so a driver middleware in the test suite no longer becomes the site of every query. `factory_cascade` gains `nested_scan_ns`, the Doctrine flush scans inside its builds, weighs without them and, when they are half or more, advises flushing once (Foundry's `flush_after()`).
- Recipes no longer risk weakening tests: polling while the case's own child processes run (`spawns_in_case`, now also on the finding) points to the children instead of a shorter interval or a fake clock; turning DBAL profiling off comes after checking that no test reads the `db` collector; and a repeated Foundry or Symfony setup is built once where `dama/doctrine-test-bundle` keeps it, never in `setUpBeforeClass()` under its rollback.

## [0.2.0] - 2026-12-13

- Include PHPUnit `#[Before]` and `#[After]` hooks in setup and teardown. Count `PDO::prepare` in stall timings and `total_sql_ops` without increasing `sql_ops`.
- Profile ParaTest, Pest and Artisan parallel runs and explicit PHPUnit process isolation with private per-worker traces. Count observed workers, reject incomplete traces, and keep the anonymous pipe for serial runs.
- Combine CI shards with `dawdle merge` in PHP alone. Identify the slowest runner, estimate a file split using LPT, and compare the resulting `dawdle/1` report with `diff`.
- Report GC yield, high-frequency or low-yield collection and net memory growth across cases. Classify sleeps as fixed or polling and point waits and sleeps to non-vendor callers when available.
- Flag boot or reset work without observed SQL or HTTP, repeated kernel lifecycles, heavy Doctrine identity maps and repeated fixture setup in Symfony and Laravel suites.
- Distinguish manual schema resets from Laravel reset traits, identify dominant slow PDO operations, and report active Symfony, Doctrine and Laravel debug collection. Keep SQL, parameters and command arguments out of reports.
- Extend `dawdle/1` additively. Rebuild any manually supplied `DAWDLE_SO` to match the new private trace records.
- Separate outbound HTTP transport from client wrappers and flag Redis operations (including flushes and `KEYS`), key generation and derivation, mail delivery, Blade, synchronous Laravel jobs and directory scans. New `dawdle/1` signals include call counts and caller sites without recording arguments.
- Compare saved reports with `dawdle diff`, including JSON output and optional CI regression thresholds, without building the native module.
- Profile serial `php artisan test` through Laravel Collision, keeping the command’s exit code and JSON output separate from runner logs.
- Build locally on Apple Silicon and test natively on macOS arm64 and Linux aarch64 with PHP 8.4.
- Add a copyable workflow for coding agents and simplify installation via Packagist.
- Flag possible N+1 reads separately for HTTP requests and test bodies, and show Eloquent and Doctrine lazy-loading sites.
- Profile Laravel and Foundry factory cascades by class, distinguishing top-level builds from nested calls and reporting maximum depth.

## v0.1.0 — 2026-12-13

- Profile serial PHPUnit and Pest cases locally with a native PHP CLI observer on Linux, PHP 8.2–8.6.
- Rank slow tests and attribute time to framework setup, database work, fixtures, hashing, sleeps and other selected operations.
- Export the `dawdle/1` JSON report, including runner time, per-file totals, bounded findings and explicitly excluded cases.
- Choose the PHP binary and build a checked module in a private cache, without global PHP configuration.

[0.3.0]: https://github.com/e-aleixandre/dawdle/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/e-aleixandre/dawdle/compare/v0.1.0...v0.2.0
