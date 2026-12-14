# Changelog

## [Unreleased]

- **Breaking: `dawdle/2` replaces `dawdle/1`.** The report has two levels: where the time went (`totals`, layers, `files`, `outside`, plus a new top-level `frameworks`) and what to investigate (`findings`, replacing `signals`). `merge` and `diff` read `dawdle/2` only; `diff` writes `dawdle-diff/2`.
- Findings are aggregated over the whole suite by kind and location, weighed by the exposure of every contributing case with no per-case threshold, with `cases`, `files`, up to three `examples`, `framework` and `advice`. `--min-ms` is now the minimum suite-wide exposure of a finding. A `repeated_reads` finding with 10 or more identical SELECTs is always reported.
- Locate findings by `site` (`file:line` of the first application frame) and `packages` (Composer packages between the call and that frame, innermost first; names only, never vendor paths). `first_site` and `recommendation` are now `site` and `advice`.
- Advice follows the framework the finding's cases use: Laravel, Symfony / Doctrine / Foundry or generic.
- Add `hotspot` findings: located boundary and process calls without a diagnosis, and layers holding at least 10% of case time that findings explain less than half of, with `top_files` and "No specific cause found." advice.
- Rename `sql_lock_or_stall` to `slow_sql`. Merge `request_repeated_reads`, `body_repeated_reads` and `factory_repeated_reads` into `repeated_reads` with `scope`, and `hashing` and `factory_hash` into `password_hashing` with `scope`. Merge `gc` into `gc_thrashing`.
- Remove findings that only repeated a layer already in `totals.layers_ns`: `kernel`, `eloquent`, `faker`, `mockery`, `prophecy`, `cake_orm`, `cake_fixtures`, `fixtures`, `factory`, `laravel_boot` and `database_reset`; and `repeated_sql`. `wait_or_spawn`, `redis`, `crypto_kdf`, `mailer`, `blade`, `bus` and `filesystem_scan` become `hotspot` findings.
- `memory_retention` names `retained_over` (`case` or `file`) in its examples instead of `scope`.
- `dawdle diff` compares findings by kind and location with no top-10 truncation, and also compares their case counts. `dawdle merge` re-aggregates findings across shards (`files` counts a file split across shards once per shard), recomputes layer hotspots from the merged totals, applies the highest `min_ms` and sums `outside` across shards. Its summary ends with the findings.
- A test that calls `exit()` (or hits a fatal error) now also marks the report `partial`, because the process stopped early; Dawdle exits 2 when the runner exited 0.
- Findings with a location rank first by suite exposure; layer hotspots follow, since a layer total always outweighs the sites inside it. Terminal summary: Level 1, then up to five located findings with weight, cases, files, place and advice, the heaviest `repeated_reads` with 10 or more identical SELECTs, and at most two layer hotspots.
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
