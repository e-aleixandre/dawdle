# Changelog

## [Unreleased]

- Keep the report when the runner is killed. Every test process writes its cases to a private trace as they end, so a CI timeout (`SIGTERM`), the OOM killer (`SIGKILL`) or Ctrl-C leaves a report of the completed cases, marked with the additive `partial` and `incomplete_processes` fields, a terminal warning and a non-zero exit. A worker dying under a green coordinator no longer discards the other workers' cases.
- Serial runs, including `php artisan test`, use the same private spool as parallel runs instead of a pipe. A forked child that outlives the runner no longer delays Dawdle or inflates `runner_ns`, and serial Artisan no longer depends on how Collision spells the runner command.
- Exclude a case that calls `exit()` (or hits a fatal error) as `aborted` instead of counting it as valid.
- Past 4,096 distinct SQL statements in one case, keep counting without slowing down: the per-case table no longer scans every slot for each new statement.

- Profile the children when the PHPUnit configuration sets `processIsolation="true"`, without the CLI flag. A run whose cases were all excluded still writes its report but exits non-zero, and a per-test isolation exclusion now points to `--process-isolation` instead of suggesting to disable isolation.
- Add an `outside` block to `dawdle/1`: observed work outside `TestCase::run` (bootstrap, class-level hooks, shutdown) by position, layer and event, with process spawns and the caller of the slowest wait. The terminal summarizes it when material.
- Recognize library retry back-off between outbound HTTP attempts: `outbound_http` gains `retry_sleeps`, `retry_sleep_ns` and `multi_wait_ns`, and `sleep.pattern` gains `http_retry` when no child process is involved. Boundary signals report `nested_sleep_ns`, and advice points to the failing request before faking a wrapper such as the bus.
- Detect `repeated_fixture_world` across worker and isolated processes, with a `processes` count.
- `dawdle diff` compares `outside_ns` when both reports have it. Rebuild any manually supplied `DAWDLE_SO`.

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
