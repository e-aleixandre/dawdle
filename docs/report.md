# Dawdle report

When profiling, `--format json` writes a single indented `dawdle/2` document to stdout. `--out` saves the same document. Treat fields as additive within this schema. Check the runner exit status and whether any cases were excluded before drawing conclusions. The CLI and JSON are the public interface; the native trace formats are internal.

`dawdle/2` replaces `dawdle/1`: the `signals` object is gone and `findings` takes its place (see [what changed](#from-dawdle1)). Reports of one schema are never read as the other: `merge` and `diff` accept `dawdle/2` only.

To aggregate CI shards into another `dawdle/2` report, use [`dawdle merge`](merge.md). To compare two saved reports without the native module, use [`dawdle diff`](diff.md). Its output has a separate schema, `dawdle-diff/2`.

## Two levels

1. **Where the time went** (measurement): `totals`, `files`, `slowest`, `excluded`, `outside`, `workers`, `partial`, `frameworks` and `database_drivers`. Exclusive layers sum exactly to `wall_ns`. Start here to see what the suite spends time on.
2. **What to investigate** (`findings`): one entry per cause, aggregated over the whole suite. Each says where to look and what to try. Start here to decide what to change.

```json
{
  "schema": "dawdle/2",
  "dawdle_version": "0.10.0",
  "php": "8.3.6",
  "runner_exit": 0,
  "runner_ns": 38000000000,
  "min_ms": 10.0,
  "scope": "TestCase::run in the serial runner process",
  "partial": false,
  "incomplete_processes": 0,
  "frameworks": ["laravel"],
  "database_drivers": ["mysql"],
  "totals": { "tests": 120, "invalid_tests": 0, "wall_ns": 30000000000, "cpu_ns": 11000000000, "child_cpu_ns": 0, "...": "other metrics" },
  "outside": { "wall_ns": 1200000000, "...": "work outside the cases" },
  "excluded": [],
  "findings": [
    {
      "kind": "password_hashing", "scope": "factory",
      "exposed_ns": 2300000000, "cases": 118, "files": 14, "max_cost": 12,
      "framework": "laravel",
      "advice": "Observed bcrypt cost 12 in tests (cost 4 is ~256x faster). Use the lowest hashing cost in tests: ...",
      "examples": [{ "file": "tests/FooTest.php", "method": "testFoo", "case_index": 1, "exposed_ns": 21000000,
        "max_cost": 12, "site": "database/factories/UserFactory.php:31" }]
    }
  ],
  "slowest": [{ "file": "tests/FooTest.php", "method": "testFoo", "case_index": 1, "wall_ns": 900000000, "cpu_ns": 60000000, "child_cpu_ns": 0 }],
  "files": { "tests/FooTest.php": { "...": "metrics of that file" } }
}
```

The run's outcome, `totals`, `outside` (when present), `excluded` and `findings` come first and `files` comes last, so a reader that only takes the beginning of a large report (`jq '.findings[:10]'`, or the first lines) still gets the summary and sees what case time leaves out. Key order is a convenience, not part of the contract.

- `dawdle_version`: the version that made the report. Reports up to 0.9.0 do not have it. Versions can classify time differently, so [`diff`](diff.md) and [`merge`](merge.md) warn when they are not the same. A merged report has `mixed` when its shards differ, and `unknown` when none says.
- `runner_exit` is the test command's status. `runner_ns` measures the entire command, including bootstrap and teardown, not the module build.
- `min_ms`: inclusive minimum **suite-wide exposure per finding** (default 10). Zero includes any positive exposure. `findings` and `files` are lists/objects even when empty. See [Findings](#findings).
- `frameworks`: frameworks and libraries whose hooks fired anywhere in the run, from `laravel`, `symfony`, `doctrine`, `foundry` and `cakephp`. It describes the run; it is not a version check.
- `database_drivers` (since 0.6.0): the database drivers the test processes connected with, sorted and without repeats. A PDO connection adds its DSN's driver name, the part before the first colon in lowercase (`mysql`, `pgsql`, `sqlite`, `sqlsrv`, ...); a `mysqli` connection or statement adds `mysqli`. Only connections that opened count, inside cases or outside them: not one that threw or returned `false`, nor `new mysqli()` without arguments, which only initializes the object (a `mysqli::__construct` that fails with error reporting off, not the default since PHP 8.1, still counts). Nothing else of the DSN is read: no host, database, file or credentials. A `uri:` DSN and a DSN alias from `php.ini` name no driver. Use it to know which database the tests really ran against, whatever `phpunit.xml` or `.env` say: CI often overrides them. A process stopped before its footer adds none. Empty when no connection was observed; absent in reports before 0.6.0.
- `totals.tests` counts valid observed invocations of `TestCase::run`, not
  declared tests or passing tests. Add `totals.invalid_tests` (excluded
  invocations) for the full observed count. A case marked skipped or incomplete
  **inside** `run` can still count as valid.
- If a suite requirement or `setUpBeforeClass` skips a class **before** `run`,
  those cases appear in neither count, even if PHPUnit includes them in its
  summary. Zero invalid cases does not establish full coverage. To investigate
  a mismatch, check the runner's skip reasons (`--display-skipped` on PHPUnit
  10+) and individual JUnit `<testcase>` nodes rather than summing nested suites.
- `excluded` contains the first ten as `case_index`, `file`, `method` and `reason` (`fiber`, `stack`, `depth`, `aborted` or `process_isolation`). `totals.excluded_by_reason` (since 0.6.0, only when some case was excluded) counts all of them by reason, so it adds up to `totals.invalid_tests` even past the ten listed; the terminal shows these counts. Cases that start, suspend and resume PHP Fibers are timed like any other; `fiber` excludes only a case with more than 16 fibers at once that run nested or wait suspended inside observed calls, one suspended inside a factory build or a Doctrine flush scan, or one whose `TestCase::run` itself runs inside a fiber. Excluded cases contribute no timing or findings. With no valid cases, totals contain only the basic counts, wall time and empty layers; Dawdle still writes the report but exits with the runner's failure status, or 2 if the runner succeeded. A case that calls `exit()` or ends in a fatal error is excluded as `aborted`, and the process stopped early, so the report is also `partial`.
- `partial` is `true` when `incomplete_processes` test processes stopped before finishing, for example after a CI timeout (`SIGTERM`), the OOM killer (`SIGKILL`), Ctrl-C, or an `exit()` or fatal error inside a test. The report keeps every case those processes completed; the case running at the stop is missing or excluded as `aborted`. Dawdle writes the report and exits with the runner's status, or 2 if the runner still succeeded (a coordinator can hide a dead worker). With `pcntl` in the PHP running Dawdle (Dawdle loads a shared `pcntl` module itself), a `SIGTERM` or `SIGINT` sent only to the controller is forwarded to the runner, and a signal sent to the whole process group (CI cancellation, Ctrl-C) no longer stops Dawdle before it writes the report. Without any completed case there is no report. A malformed trace is an error, not a partial report.
- `slowest` lists up to ten valid cases by `wall_ns` descending, with their [CPU time](#cpu-time). Indices are 1-based in trace order **including exclusions**, so repeated invocations remain distinguishable without exporting dataset values.
- `scope`: by default, `TestCase::run` in one serial runner. For `php artisan test`, this is the PHPUnit or Pest child, not Artisan. `runner_ns` and `runner_exit` still describe the entire Artisan command.
- `files`: keyed by path relative to the working directory (using `../` for external paths), sorted by `wall_ns` descending.
- `totals` and each `files` entry share these valid-case metrics. Sums, except the
  `*peak*` and `max_*` values, which are maxima:
  - `cpu_ns`, `child_cpu_ns`: see [CPU time](#cpu-time)
  - `tests`, `wall_ns`, `setup_ns`, `http_ns`, `clipped_tests`, `pest_tests`, `db_without_pdo_tests` (database-layer activity without observed PDO or `mysqli` statements)
  - `clipped_limits`, only when some case clipped: the cases that overflowed each bounded table, by name (`sql_templates`, `managed_scans`, `factory_classes`, `lifecycle_hooks`, `gc_callers`; see [Semantics and limits](#semantics-and-limits))
  - `layers_ns`: exclusive ns per layer (`managed`, `orm`, `pdo`, `kernel`,
    `hasher`, `sleep`, `process`, `gc`, `profiler`, `factory`, `mockery`, `setup`, `body`, `teardown`, `request`, `other`, ...).
    Layers sum exactly to `wall_ns`. Layer time is not repeated as a finding unless something specific explains it or no finding does (see `hotspot`).
    The `pdo` layer and its events (`Connect`, `Prepare`, `Execute`, `Direct`, `Fetch`, `Transaction`) hold `mysqli` calls too, object and procedural: connections, `query`, `real_query`, `multi_query`, `execute_query`, prepares, statement executions, transactions and savepoints, and as `Fetch` the row fetches and the results read later (`store_result`, `use_result`, `next_result`, `reap_async_query`, `poll`, a statement's `get_result` and `store_result`). Only the statement calls themselves count for `slow_sql`. The names stay those of `dawdle/2`; `database_drivers` says which API ran.
    Directory scans that a framework makes on its own while it boots (Laravel's bootstrap and boot, including the console or HTTP kernel's own bootstrap, a Symfony kernel boot or container build), with only vendor code between the scan and the boot, count in that boot's layer (`laravel_app`, `kernel`), not in `filesystem_scan`: a scan from application code inside the boot, such as a service provider, keeps its own `filesystem_scan` site.
    The SQL statements and child processes that a database reset runs count in `database_reset`, not in `pdo` or `process`: they are the reset's own work, such as migrations or a schema dump loaded with the database client. The resets are Laravel's `RefreshDatabase`, `DatabaseMigrations`, `DatabaseTruncation`, `migrate:fresh`, `migrate` and `migrate:rollback`; Doctrine's `SchemaTool` `createSchema`, `dropSchema`, `dropDatabase` and `updateSchema` (`SchemaTool`), the fixtures `ORMPurger::purge` (`OrmPurge`), and Doctrine Migrations' `DbalMigrator::migrate` and `TableMetadataStorage::ensureInitialized` (`DoctrineMigrate`); and Foundry 2's ORM and MongoDB schema resetters (`resetBeforeFirstTest`, `resetBeforeEachTest`), behind both its `ResetDatabase` trait and attribute (`FoundryReset`); the global stories Foundry loads after a reset stay fixture work. Loading a Laravel schema dump (`SchemaLoad`) is also `database_reset`.
  - `events`: per event `calls` and `inclusive_ns`. Inclusive times overlap and
    must not be added together. A call inside a PHP Fiber counts only while its fiber
    runs: the time it waits suspended belongs to whatever runs meanwhile. With
    fibers, `repeated_reads` keeps one request scope at a time: a test request that starts
    while no other request is running opens a fresh scope, even if another one waits suspended
    in a fiber, and a request that resumes continues in whichever scope is open. Requests that
    fibers interleave can therefore split or mix their repeats; the test body's reads never join them. Some events count what boots repeat: `ConfigReload`
    and `RouteReload` are Laravel's `LoadConfiguration::loadConfigurationFiles` and
    `RouteServiceProvider::loadRoutes` in a later application bootstrap than the
    first one of the process that loaded them (config and routes not cached), and
    `BuildContainer` is a Symfony `Kernel::buildContainer`, one per container the
    kernel builds instead of loading it from its cache (`Compile` keeps
    `ContainerBuilder::compile` and `Kernel::dumpContainer`). `SchemaLoad` is
    Laravel loading a schema dump (`load` of a class in `Illuminate\Database\Schema\`)
    while it migrates; with it, advice no longer suggests `php artisan schema:dump`.
  - SQL: `sql_ops`, `sql_template_calls`, `sql_distinct_per_case_sum`,
    `sql_repeats`, `peak_template_count`, `max_sql_op_ns`, `stalled_sql_ops`,
    `stalled_sql_ns`, `ddl_ops`, `truncate_ops`, `reset_pdo_ns`. Only counts
    and timings; no SQL text, hashes or parameters. `max_sql_op_ns` and the
    stalls leave out schema work: manual DDL and truncation, and statements
    run by a database reset.
  - Managed set: `scans`, `visits`, `revisited`, `flushes`, `growth_ns`,
    `growth_cases`.
  - `setup_ns` includes `setUp` and per-test `#[Before]` hooks dispatched by
    PHPUnit, including time in nested calls. `setup_sql_ops` and `setup_flushes`
    exclude observed boot and database reset work. `#[After]` hooks join
    `tearDown` in teardown. Calling an attributed helper directly from the test
    body does not start a hook phase.
  - Runtime: `sleeps`, `max_sleep_ns`, `spawns`, `gc_calls`, `explicit_gc_calls`, `explicit_gc_ns`, `gc_collected`,
    `mem_retained_bytes` (signed), `peak_mem_bytes`, `peak_increase_bytes`.
  - Other counters: `kernel_inits`, `fixtures_inclusive_ns`.
  - Factories: `factory_sql_ops`, `factory_peak_template_count`,
    `factory_peak_select_count`, `factory_pdo_ns`, `factory_hash_ns`.
    When logical factory builds were observed, `factory_profile` contains
    `calls`, `top_level`, `nested`, `max_depth`, `inclusive_ns` (all roots),
    `cascade_ns` (roots with at least one nested build) and `cascade_scan_ns`
    (Doctrine flush scans inside those roots).

### CPU time

`wall_ns` is elapsed time: it grows when the test computes, when it waits and when other programs keep the processor busy. `cpu_ns` is only the time a processor spent running PHP, so it helps to tell computing from waiting, and changes much less with the load of the machine. Both are in `totals`, in each file and in each `slowest` case.

- **`cpu_ns`:** the PHP process inside the test cases, user and system time, **with all its threads** (some image and compression libraries start them). With threads it can be more than `wall_ns`.
- **`child_cpu_ns`:** the child processes that ended and that PHP waited for during the case, with the children they waited for in turn. It is never part of `cpu_ns`. A child counts whole in the case where PHP collects it (`proc_close()`, `exec()`, `pcntl_wait()`, Symfony's `Process` when it sees the end), so one started in a test and stopped in `tearDownAfterClass` counts in none. Nor does one that PHP never collects or that detaches.
- **Not included:** the CPU of a database, Redis or browser server, which is never visible from PHP: a heavy query looks like waiting. SQLite is the exception, because it runs inside PHP. Work [outside the tests](#outside-cases) and excluded cases have no CPU time.
- **Do not add the two up as the CPU of the whole run when a test starts another profiled suite.** With [`--children`](#parallel-runners), the inner suite's CPU is in `cpu_ns` of its own cases and again in `child_cpu_ns` of the test that started it. PHPUnit's process isolation and ParaTest do not have this overlap.
- **When the system refuses a reading,** that case has no CPU time. The totals and files leave it out too, since a partial sum would pass for the whole one; the other `slowest` cases keep theirs.
- **Dawdle's own work** inside a case counts in `cpu_ns`, as it does in `wall_ns`: compare profiled runs only with profiled runs. Writing the trace and the report is in neither. See [what Dawdle costs](https://github.com/e-aleixandre/dawdle/blob/main/bench/README.md).
- **Not by layer or finding.** Reading CPU time takes a system call, about ten times a clock read (250 ns against 26 ns on Linux x86-64). Once at each end of a case that is below a microsecond per test. Once per observed call it added 7% to 10% of CPU to two small suites of short calls, and would count its own cost in the fastest ones, such as row fetches.
- **It is not exact.** The same code used up to 20% more CPU in one run than in another on a busy shared server: processors that share caches and power slow each other down. Repeat a run before you trust a difference of that size.

Reports up to 0.9.0 do not have these fields. Absent means not measured, never zero.

### Parallel runners

Dawdle selects worker collection for `vendor/bin/paratest`, Pest and
`php artisan test` with `--parallel` / `-p`, and PHPUnit with
`--process-isolation` or `processIsolation="true"` in its configuration. Leave these flags **after** the runner. The CLI keeps
the ordinary PHP ini scan list and appends a private directory via
`PHP_INI_SCAN_DIR`. Each PHP CLI child must use a compatible PHP binary,
inherit that environment and wait for its own workers. No global ini changes
are needed.

**`--children`.** For a command that is not a PHP runner but starts them, such
as `composer test`, a shell script or a tool that runs several suites one after
another or at once, put `--children` before it: `dawdle --children composer test`.
The command runs as given (a name is looked up in `PATH`, a path must be an
executable file), with the same private ini scan directory and spool as
workers, and every PHPUnit or Pest process below it adds its cases to one
`dawdle/2` report. `workers` counts the test processes that ran cases, and
`runner_exit` is the command's exit status, which Dawdle exits with too,
unless no valid case or only part of them was observed: then it is never 0. Every PHP the
command starts loads the module, including Composer or a PHP orchestrator,
but only processes that run cases write a trace. The test processes must run
the PHP that runs Dawdle (`--php`) and keep `PHP_INI_SCAN_DIR`: a runner
started with `php -n` or another PHP binary is not observed, and if none is,
there is no report. The rules below apply as for any worker.

- `workers` is the number of traces with observed cases, **not** the requested
  concurrency. A coordinator or helper that never runs a case creates no trace,
  and an isolation parent removes the one its first handed-off case opened, so
  stopping it never adds a stopped process.
  A fresh process per test can mean many workers without any concurrency.
- `runner_ns` measures the outer command, including worker startup and waits,
  not post-run aggregation. `totals.wall_ns` **sums** valid case times across
  processes; it can exceed `runner_ns`. The exclusive layers still sum exactly
  to `wall_ns`. Peak memory is the largest observed peak, not combined RSS.
- `case_index` follows trace order within a worker, offset by all preceding
  traces (filename order), not a global timeline. File totals and findings
  are combined across processes; warm-up exclusions and memory series stay process-local.
- Every test process, serial or not, opens a private file (`0600`) on its
  first case under `DAWDLE_SPOOL_DIR` (`0700`) and appends each case when it
  ends. A process that stops early, or ends a case with `exit()`, leaves a trace
  that never completes: its completed cases count and the report is `partial`. Missing headers, malformed records
  or no observed workers mean **no report**. The CLI removes the spool and
  temporary ini on exit, including runner failures; killing the controller
  forcibly can leave files in `TMPDIR`.
- Coverage is observational. PHP started with `-n`, a stripped environment,
  workers dying before their first case, failure to create a trace (check
  stderr and free space), or a child with a different PHP ABI can leave no
  trace. Compare case counts with the runner. A nested test
  suite inheriting the environment can also contribute cases. Detached workers
  and threaded runners are not supported.

**Process isolation.** With `--process-isolation`, Dawdle counts
`TestCase::run` in the executing PHPUnit child, not the waiting parent. This
was exercised with PHPUnit 9.6, 11.5 and 12.5, and with 13 in the weekly CI
run on the newest releases. Cases skipped before a child starts may be absent. Without the flag, Dawdle reads only the `processIsolation`
attribute of the configuration PHPUnit would load (`-c` / `--configuration`,
a file or a directory, otherwise `phpunit.xml`, `phpunit.dist.xml` or
`phpunit.xml.dist` in the working directory; none with `--no-configuration`),
without network access. Like PHPUnit, it accepts `true` in any case. Per-test
attributes are not parsed: in serial mode such a case is excluded as
`process_isolation`; add `--process-isolation` after the runner to measure it,
knowing that it then isolates every test. If a parallel runner also enables
isolation by XML or attribute, the observer recognizes the PHPUnit handoff
and drops the waiting parent.

### Outside cases

`outside` describes observed work in runner processes **outside**
`TestCase::run`: bootstrap files, data providers, `setUpBeforeClass` and
`tearDownAfterClass`, PHPUnit itself and shutdown. It never changes `totals`;
`totals.wall_ns` still sums case time only.

```json
"outside": { "wall_ns": 44310000000, "before_first_ns": 44250000000, "between_ns": 40000000,
  "after_last_ns": 20000000, "layers_ns": { "process": 44100000000, "...": 0 },
  "events": { "Wait": { "calls": 1, "inclusive_ns": 44100000000 } }, "sql_ops": 0, "spawns": 1,
  "max_wait_ns": 44100000000, "max_wait_site": "tests/bootstrap.php:12",
  "max_wait_packages": ["symfony/process"] }
```

- `wall_ns` runs from module startup to request shutdown, minus valid and
  excluded case time and Dawdle's own trace writes. The phases split it by
  **position**, not cause: before the first case, between cases and after the
  last; they sum to `wall_ns`.
- `layers_ns` uses the case layers and sums exactly to `wall_ns`. Time with no
  observed call open is `other`. `events` has per-event `calls` and
  `inclusive_ns`, as for cases. Beyond 256 nested observed calls, deeper
  calls are charged to their observed ancestor.
- `sql_ops` counts PDO and `mysqli` executions and direct statements. `spawns` counts
  `proc_open` and synchronous commands. `max_wait_ns` is the longest outermost
  process wait (`proc_close`, `pcntl_waitpid`, Symfony `Process::wait` or a
  synchronous command). `max_wait_site`, when known, is the first
  application caller of that wait, and `max_wait_packages` the Composer
  packages between the wait and that caller, innermost first (as `site` and
  `packages` in [findings](#location)). No command, argument or SQL is recorded.
- With workers, `outside` **sums** the processes that ran cases, valid or
  excluded, including each isolated child's bootstrap, and keeps the site of
  the slowest wait. It can exceed `runner_ns`. A coordinator, or an isolation
  parent that hands every case off, contributes nothing; its waiting time
  during a handoff is never counted. [`dawdle merge`](merge.md) sums it
  across shards in the same way.
- The terminal shows the total, the part before the first case and
  `max_wait_site` when `outside` is at least 1 s and 10% of observed time
  (outside plus cases); so does the summary of `dawdle merge`.

## Findings

`findings` answers "what should I look at first?". Dawdle groups what it saw in every case into causes, adds them up over the **whole suite** and ranks them.

A finding has one `kind` and a location. Cases that share both are one finding, however many cases or files they come from: 118 cases that hash a password at the same factory line are one `password_hashing` finding, not 118 entries. Password hashing through the framework's hasher is located by `scope` alone, whatever line called it (see [Kinds](#kinds)), since one test setting decides its cost.

```json
{ "kind": "sleep", "pattern": "http_retry", "site": "app/Services/Mailer.php:42",
  "packages": ["aws/aws-sdk-php"], "exposed_ns": 1840000000, "cases": 6, "files": 2,
  "calls": 21, "max_sleep_ns": 400000000, "framework": "laravel", "advice": "...",
  "examples": [{ "file": "tests/MailTest.php", "method": "testSend", "case_index": 14,
    "exposed_ns": 410000000, "calls": 4, "max_sleep_ns": 400000000, "spawns_in_case": 0 }] }
```

- **Identity:** `kind` plus the location fields present: `layer`, `pattern`, `scope`, `site`, `packages`, `file`, `factory` and `collectors`. [`merge`](merge.md) matches findings by exactly these; [`diff`](diff.md) also follows a `site` whose line moved.
- **`exposed_ns`:** the time at stake, **summed over every case that contributed**, with no per-case threshold. Fifty cases that each lose 5 ms are a 250 ms finding. Each kind defines what it counts (see [the table](#kinds)).
- **`cases`, `files`:** how many cases and distinct files contributed. Use them to tell one slow test from a cause spread across the suite. Hotspots on a whole layer have `files` but no `cases`.
- **`examples`:** up to three contributing cases, by exposure, descending. Each has `file`, `method`, `case_index` (1-based, in trace order including exclusions), its own `exposed_ns` and the kind's extra evidence for that case, and its `site` when the finding has none of its own (`password_hashing` through a framework's hasher, `explicit_gc` from a library). Dataset values are never recorded.
- **`framework`:** `laravel`, `symfony`, `doctrine`, `foundry` or `generic`: the one the finding's own cases use, not just the one the suite has. It picks the wording of `advice`.
- **`advice`:** a next step, concrete for that framework. See [Advice](#advice).
- Findings are ranked by the time each adds to the others, then by `cases`. For most findings that is `exposed_ns`. A layer [hotspot](#hotspot) weighs only the part of its layer that the other findings do not explain, so it ranks among the located findings instead of burying them or being buried. A finding with `nested_sleep_ns` weighs `exposed_ns` minus that sleep, which the `sleep` finding already reports, so a job or a setup that mostly sleeps ranks after the sleep. Likewise, a `factory_cascade` weighs without its `nested_scan_ns`, the Doctrine flush scans inside its builds, which `growing_managed_set`, `heavy_identity_map` or the `managed` and `scan_other` layers report, and a `shared_lifecycle` hook without its `nested_hash_ns` and `nested_reset_ns`, which `password_hashing` and `destructive_db_reset` report. `exposed_ns` itself is never reduced. Findings overlap: **never add them up as savings**.
- Counters that add up across cases are also on the finding itself: `calls`, `retry_sleep_ns`, `nested_sleep_ns`, `nested_scan_ns`, `nested_hash_ns`, `nested_reset_ns`, `stalled_ops` and `processes` are sums; `peak_select_count`, `max_sql_op_ns`, `max_sleep_ns`, `spawns_in_case`, `max_cost` and `max_time_cost` are maxima; `has_subprocesses` is true if any case had one. All other per-case evidence (such as `scans` or `ddl_ops`) is in `examples`.

### `--min-ms`

`--min-ms` is the minimum **suite-wide** exposure of a finding, not of a case. Default 10 ms; zero keeps any positive exposure. It changes which findings are listed, never what is collected, `totals` or `files`.

One exception: **`repeated_reads` is always reported when the same SELECT text was prepared or sent at least 10 times in one scope** (`peak_select_count >= 10`), whatever its time. N+1 queries are cheap on a local database and costly on a real one. Between 5 and 9 repeats it is reported only if its exposure reaches `--min-ms`; below 5 it is not tracked.

### Location

`site` and `packages` say where a call came from, without vendor paths:

- `site`: `file:line` of the first **application** frame that led to the call, within 64 frames, skipping eval, generated Doctrine proxies, `var/cache/` and all files in Symfony `Container<id>/` directories under `cache/` (at least six alphanumeric characters after `Container`). A filename such as `src/cache/ServiceContainer.php` alone is not a reason to skip a frame. For SQL, application classes that implement a DBAL driver, connection or statement (such as a driver middleware) carry the statement and are skipped too: the site is the code that called DBAL. It is relative to the working directory. Absent when no application frame is found.
- `packages`: the Composer packages (`vendor/name`) the call went through between the call and that application frame, innermost first, without repeats. For `Http::get()` in your code, `packages` could be `["guzzlehttp/guzzle", "laravel/framework"]`: the request goes through Guzzle, inside Laravel's client, called from `site`. Only Composer package names are recorded: never vendor paths, files or lines. A vendor directory that is not a Composer name (`vendor/bin/.phpunit`) gives no package. Absent when the call came straight from application code.

For `sleep` and `lazy_loading`, each case adds up the time of its calls by application caller and reports the one with most time, so a short first call does not hide the loop that follows it (up to 32 callers per case; later ones are not attributed). For boundaries, child processes (`process`), `slow_sql` and `destructive_db_reset`, the slowest call of the case that reaches an application caller supplies `site` and `packages`, so a fast first call does not hide a slow one after it. A later call takes the place only when it took at least twice as long and 1 ms more, so calls of similar cost keep the first one's site and their cases stay one finding. Repeated reads and password hashing keep the first such call. Until a call reaches one, the finding keeps the packages of a call made entirely inside vendor code (the first, or one much slower by the same rule), with no `site`.

### Kinds

Layer time is already in [Level 1](#two-levels). A finding exists only for a diagnosis, or for a place that Level 1 cannot show. Exposure is in ns, summed over cases. Kinds and extra fields are additive within `dawdle/2`; ignore kinds you do not know.

| Kind | Location | Exposed time | Evidence |
| --- | --- | --- | --- |
| `sleep` | `pattern` (`fixed`, `polling` or `http_retry`; more may be added), `site`, `packages` | sleep layer | `calls`, `max_sleep_ns`, `spawns_in_case` (child processes started in a case) |
| `outbound_http` | `site`, `packages` | observed transport, including waits for a response and retry back-off | `calls`, `nested_sleep_ns`, `retry_sleep_ns`; example: `multi_wait_ns`, `retry_sleeps`, `stream_wait_ns`. A stream wait with no observed request at its site has only `stream_wait_ns`, in the example |
| `slow_sql` | `site`, `packages` | PDO or `mysqli` operations of at least 250 ms | `max_sql_op_ns`, `stalled_ops`; example: `total_sql_ops` |
| `repeated_reads` | `scope` (`request`, `body` or `factory`), `site`, `packages` | `request`, `body`: SQL (`pdo` layer) time of the SELECTs that repeat 5+ times in that scope, all their calls included; `factory`: all PDO time inside factories | `peak_select_count`, `polling_cases` (body only, when present); example: `sql_ops` |
| `lazy_loading` | `site`, `packages` | inclusive time resolving Eloquent relations and initializing Doctrine collections or proxies | `calls` |
| `factory_loop` | `file` | inclusive time of independent top-level builds (20+ in a case below the cascade threshold) | `calls` (sum), `max_builds` (largest count in one case) |
| `factory_cascade` | `factory` (root class) | inclusive time of roots with children, when a case has 2+ nested calls | `nested_scan_ns` (Doctrine flush scans inside those roots); example: `top_level`, `nested`, `calls`, `max_depth`, `by_class` (with `nested_ns`, the time a class was built for another factory) |
| `factory_cascade` (`scope` `child`) | `scope`, `factory` (child class) | time the case's heaviest shared child was built for other factories, when cases of 2+ files build it | example: `nested` |
| `password_hashing` | `scope` (`app` or `factory`); `site` and `packages` only for a direct `password_hash()` call | hasher layer; `factory` is native `password_hash` inside factory frames | `max_cost`, `max_time_cost` (see below); example: `site`, `max_cost`, `max_time_cost` |
| `destructive_db_reset` | `scope` (`body` or `setup`), `site`, `packages` | PDO or `mysqli` time of manual DDL and truncation attempts | `has_subprocesses`, `ddl_ops`, `truncate_ops`; example: `ddl_ops`, `truncate_ops` |
| `growing_managed_set` | `file` | scan time of a steadily growing set: the entities visited (`managed`) and the scan's own loop and inserts (`scan_other`) | example: `scans`, `visits` |
| `heavy_identity_map` | `file` | scan time in the costliest run of heavy revisits | example: `scans`, `peak_visits`, `revisit_pct` |
| `repeated_fixture_world` | `file` | combined scenario setup time; `cases` counts the sharing cases | `has_subprocesses`, `nested_sleep_ns` (sleep inside the setup), `processes`; example: `phase`, `shared_cases`, `processes`, `setup_sql_ops`, `setup_flushes` |
| `over_booted_test` | none: one per suite | kernel, Laravel app and database reset layers | `database_reset_ns`; example: `boots`, `database_reset_ns`, `requests`, `sql_ops` |
| `kernel_reboot_churn` | none: one per suite | kernel and Laravel app layers | `container_builds`, `container_build_ns` (Symfony's `buildContainer` calls, and the inclusive time of building, compiling and dumping the container: `BuildContainer` plus `Compile`); example: `kernel_inits`, `app_refreshes`, `requests`, `container_builds`, `container_build_ns` |
| `profiler_in_test` | `collectors` | profiler layer | example: `calls` |
| `explicit_gc` | `packages` (the library that calls `gc_collect_cycles()`), or `site` when the application calls it | time of those collections, without the destructors' own observed calls | `calls`; example: `site`, the costliest line that led to the library |
| `gc_thrashing` | none: one per suite | GC layer, without the collections that code asked for | example: `gc_calls`, `gc_collected`, `collected_per_call`, `peak_mem_bytes` |
| `memory_retention` | `file` | cycle collector (`gc` layer) time in the file's eligible cases | example: `retained_over` (`case` or `file`), `retained_bytes` (net, whole file), `case_retained_bytes` (the example case), `peak_mem_bytes` |
| `shared_lifecycle` | `scope` (`setup` or `teardown`), `site` (the hook's declaration) | net time of a setUp or tearDown hook that cases of 2+ files run | `phase_ns` (its own code, in the `setup` or `teardown` layer), `nested_sleep_ns`, `nested_hash_ns`, `nested_reset_ns`, `unused_db_cases` (`setup`); example: `sql_ops` |
| `dataset_churn` | `site` (`<file>::<method>`) | the rows' time in the app boot, database reset, setUp and tearDown layers (`laravel_app`, `kernel`, `database_reset`, `setup`, `teardown`) | `wall_ns` (all rows), `body_sql_ops`, `body_requests`, `body_other_cases`, `database_reset_ns` (the part of `exposed_ns` in `database_reset`); one example: the first row's `case_index` with the method's totals |
| `hotspot` | `layer`, and `site`, `packages` for a located call | see below | `calls`, `nested_sleep_ns` (located calls); `top_files` (layers) |

Notes by kind:

- `sleep`: see [Runtime and waits](#runtime-and-waits) for `pattern`. A pattern is part of the identity: fixed and polling sleeps at the same site are separate findings.
- `repeated_reads` with `scope` `request` or `body` is a possible application N+1 (see [ORM and factories](#orm-and-factories)); `factory` is a repeated read inside factories and does not prove N+1.
- `factory_cascade` with `scope` `child` names a dependency that factories create again although the case already has one: in each case with a nested build, the class built for other factories with the most time among those the case builds at least twice, directly or for other factories (`top_level + nested >= 2`), once cases of at least two files build it. So `User::factory()->create()` followed by `Post::factory()->create()`, whose definition builds another `User`, counts, while a lone `Post::factory()->create()` does not. It explains no layer time on its own: in a case with two or more nested builds its time is also part of its root's cascade, and a child of one file stays in that root's finding. With a single nested build there is no root finding, so the `factory` or `foundry` layer can still show as a hotspot beside it.
- `shared_lifecycle` locates setup and cleanup that many test files inherit: see [Suite patterns](#suite-patterns).
- `password_hashing` through a framework's hasher, a call whose `packages` include `laravel/framework`, `illuminate/hashing` or `symfony/password-hasher`, is one finding per `scope` for the suite, without `site` or `packages`: its cost is one test setting, so splitting it by call site would only scatter it. Each example keeps its own `site`. A direct `password_hash()` call, which no hasher package leads to, keeps its `site` and `packages`, since the fix is at that line. `max_cost` is the highest bcrypt `cost` the case's `password_hash()` calls used (algorithm `PASSWORD_BCRYPT` or `PASSWORD_DEFAULT`, both `"2y"`): the `cost` in `$options` when it is an integer, or a string that holds one (such as a value read from the environment), within what PHP accepts (4 to 31), or, when there are no `$options` or they have no `cost`, the default of the PHP that ran the tests (10 before PHP 8.4, 12 from 8.4). `max_time_cost` is the highest Argon2 `time_cost` (`PASSWORD_ARGON2I`, `PASSWORD_ARGON2ID`), only when `$options` gives it the same way (1 or more): its default is not reported. Neither is reported for any other value, for `$options` that are not an array, or for another `$algo`, including `null` or an integer. Only these two option values are read: never the password, a salt or any other option. Each is left out when no call showed one; reports before 0.7.0 have neither. The advice starts with the observed value: bcrypt's time doubles with each step of cost, so `Observed bcrypt cost 12 in tests (cost 4 is ~256x faster).`; with cost 4 everywhere and no Argon2, the setting is already the lowest and the advice points to how many passwords the tests hash instead.
- `dataset_churn` locates a parametrized test (PHPUnit `#[DataProvider]` or `@dataProvider`, Pest `->with()`) whose rows spend their time on work every row repeats. The trace names a case by file and method, without its data set, so the rows of one method are grouped (a Pest test is one generated method, `__pest_evaluable_it_...`, so its `->repeat()` runs also count as rows; the method `?` is never grouped). It needs **10 or more rows** whose wrapper layers add up to **at least 60%** of their wall time and to **at least 2 ms per row**, so rows of fast unit tests, with under 2 ms of boot, reset, setUp and tearDown each, are left out, and then reaches `--min-ms` like other findings. Layers are exclusive, so a row's own SQL, sleeps and hashing are never in the wrapper time: `exposed_ns` is exactly that wrapper time, `wall_ns` the rows' total, `body_sql_ops` the statements outside setUp, `body_requests` the requests the rows ran and `body_other_cases` the rows with outbound HTTP (the `outbound_http` layer; requests to the application count in `body_requests`), a child process or a database driver Dawdle does not see. Rows that workers ran apart add up. [Merging](merge.md) adds findings up, so a shard keeps the finding only if it has 10 rows itself. Its advice tells a test whose rows run no SQL, request or other I/O that they may not need the framework's base class, and a test whose rows send requests to check input rules against `Validator::make()` (Laravel) or `ValidatorInterface` (Symfony) and keep one functional test of the endpoint; rows with SQL and no request are asked to assert read-only rows together. When the database reset is at least half the wrapper time and takes 10 ms or more per row, the advice first asks to compare with the database on tmpfs or with CI times: such resets often wait for the server's `fsync`. It explains no layer: the boot and reset findings and the layer hotspots keep reporting the same time, from another side.
- `memory_retention` qualifies by **bytes**, then is reported like other findings once its GC time across the suite reaches `--min-ms`; it ranks by that time.

### `hotspot`

A `hotspot` names where time went when no diagnosis explains it. Two forms:

- **A located call.** Boundary calls (`redis`, `crypto_kdf`, `mailer`, `blade`, `bus`, `filesystem_scan`) and child process waits and spawns (`process`) are grouped by `layer`, `site` and `packages`. Exposure is the inclusive time of the calls, so it can include time that also appears under `sleep` or `outbound_http` (`nested_sleep_ns`; see [Infrastructure boundaries](#infrastructure-boundaries)). Evidence: `calls` and `nested_sleep_ns` on the finding; `flush_or_keys_ops` (`redis`) or `spawns` (`process`) in the examples. Like any finding, they appear only when their suite-wide total passes `--min-ms`; the `site` is absent when no application frame was found.
- **A layer.** A layer (`layer`, no `site`) becomes a hotspot when all hold: it takes at least **10% of case time**; it reaches `--min-ms`; and the findings that belong to that layer explain **less than half** of it. A finding explains its own time (without its `nested_sleep_ns` and `nested_scan_ns`), shared among the layers it can explain by their time in the finding's `file`, or in the suite, and no layer is explained beyond its own time, since findings overlap. A kind can explain these layers, whatever the framework: `sleep` (`sleep`), `outbound_http` (`outbound_http`), `slow_sql`, `repeated_reads` and `destructive_db_reset` (`pdo`), `lazy_loading` (`eloquent`, `orm`), `factory_cascade` and `factory_loop` (`factory`, `foundry`), `password_hashing` (`hasher`), `growing_managed_set` and `heavy_identity_map` (`managed`, `scan_other`), `over_booted_test` (`laravel_app`, `kernel`, `database_reset`), `kernel_reboot_churn` (`laravel_app`, `kernel`), `profiler_in_test` (`profiler`), and `gc_thrashing`, `explicit_gc` and `memory_retention` (`gc`). A Foundry cascade, a growing managed set or a Laravel reboot churn therefore leaves no "no cause found" hotspot beside it. `exposed_ns` is the layer's total, `files` the files with time in it, and `top_files` the three with most (`file`, `layer_ns`, `tests`). `advice` starts with **"No specific cause found."** followed by where to start for that layer, from what the run shows: for `laravel_app`, the `WithCachedConfig` or `WithCachedRoutes` trait only for what `ConfigReload` or `RouteReload` saw loading again, and first only when those reloads take at least 15% of the layer and 100 ms (otherwise the service providers come first; a trait the project's installed Laravel lacks is not named); for `database_reset`, after `DatabaseMigrations`, `DatabaseTruncation` when it ran (it resets before each test that uses it: the advice names it, with what a transaction-based reset would require: no data committed for other connections or processes, and no ids restarting after `TRUNCATE`), with Laravel `php artisan schema:dump` unless `SchemaLoad` shows a dump already loads, and otherwise what rebuilt the database (Foundry's `ResetDatabase` without `dama/doctrine-test-bundle`, Doctrine Migrations, `SchemaTool` or the fixtures purger) and how to build it once, and from 5 s a check of the database server's write durability (`fsync`); for `gc`, kernel shutdowns between tests when Symfony starts a kernel at least once for every two collections; for `kernel`, `cache:warmup` only when the kernel built its container once (a cold cache), and what invalidates the cache when it built it more often (`BuildContainer`); for `autoload`, `opcache.file_cache` first when the cases ran in about one process each (more than one test process, with at most two cases each on average, as with process isolation or a worker per case): each process compiles again what OPcache only kept in its memory. The layer hotspot is recomputed when [reports are merged](merge.md).

A located hotspot counts as an explanation for its layer, so a heavy `redis` site does not also produce a layer hotspot of the same size.

### Advice

`advice` is chosen by the framework **the finding's cases actually use**, from the hooks that fired in those cases, not from the project's `composer.json`. A suite with Laravel and Symfony code gets Laravel advice for the finding whose cases ran Laravel. If no framework is recognized, the advice is generic. A `password_hashing` site whose packages do not include the framework's hasher (`laravel/framework`, `illuminate/hashing`, `symfony/password-hasher`) calls `password_hash()` directly, out of reach of the framework's test settings: its advice is to make the cost configurable at the site and use the lowest one in tests.

| Finding | Laravel | Symfony / Doctrine / Foundry | Generic |
| --- | --- | --- | --- |
| `password_hashing` | `BCRYPT_ROUNDS=4` in `phpunit.xml`, and if it is already set, a check that `config/hashing.php` reads it (factory scope: hash once with `static::$password ??=`) | `when@test` in `security.yaml`, `algorithm: auto`, `cost: 4`, `time_cost: 3`, `memory_cost: 10`, and if it already is, the number of hashes or hashers outside `security.yaml` | lowest cost in the test environment |
| `repeated_reads` | one query for all rows, or reuse the result; if it loads a relation, `with()` / `load()` and `Model::preventLazyLoading()` | the same; if it loads an association, `JOIN FETCH` or `addSelect` | one query for all rows, or reuse the result |
| `lazy_loading` | eager loading with `with()` / `load()`; `Model::preventLazyLoading()` | `JOIN FETCH` or `addSelect` | load items in one query |
| `factory_loop` | bulk insert plain rows when model events are not needed | batch flushes; `flush_after()` for Foundry-managed persistence | build fewer records or insert together |
| `factory_cascade` | `for()` or `recycle()` | pass created objects, or build once in a Foundry Story; when flush scans are half of it or more, flush once with Foundry's `flush_after()` | create shared rows once; mostly flush scans: flush once after the builds |
| `repeated_fixture_world` | `$seed = true` with `RefreshDatabase` | build once so `dama/doctrine-test-bundle` keeps it (Foundry Story in `global_state`, or the test bootstrap), never `setUpBeforeClass()` under DAMA (Doctrine alone: `setUpBeforeClass()`) | `setUpBeforeClass()` |
| `destructive_db_reset` (`setup`, `CREATE`/`ALTER`/`DROP`) | create the schema once and roll back only data (`RefreshDatabase`) | create the schema once and roll back only data; under `dama/doctrine-test-bundle`, on MySQL and MariaDB the statements also commit its transaction | create the schema once and roll back only data |
| `destructive_db_reset` (`setup`, `TRUNCATE` only) | `RefreshDatabase` | with a Symfony kernel: `dama/doctrine-test-bundle` instead of the truncation; Foundry `ResetDatabase`. Doctrine alone: create the schema once, `beginTransaction()` in `setUp()` and `rollBack()` in `tearDown()` | roll back a transaction per test |

Whatever the framework, `destructive_db_reset` with `TRUNCATE` only adds that `TRUNCATE` rebuilds even an empty table on MySQL, MariaDB and PostgreSQL, so `DELETE` or skipping empty tables is cheaper on small ones; and when its statements average 10 ms or more, that their cost can depend on the database server's `fsync` and durability settings.
| `sleep` (fixed, no library) | `Sleep::fake()` (also when the sleep runs inside `laravel/framework`) | `MockClock` through `ClockInterface` (also inside `symfony/clock`) | inject a clock or sleeper |
| `outbound_http` | `Http::fake()` | `MockHttpClient` | Guzzle `MockHandler`, or stub the transport |
| `profiler_in_test` | do not enable the query log | check explicit profiler opt-ins vs global collection; distinguish DBAL logging from profiling (check the `db` collector first) | |

Advice is guidance, not a prescription. A `sleep` inside a library, or `outbound_http` through a package, names the innermost package that is not just an HTTP transport (Guzzle and its `psr7` and `promises` parts), because the fix is usually to configure or replace that client: with `guzzlehttp/guzzle` and `aws/aws-sdk-php` in `packages`, the advice names `aws/aws-sdk-php`. A transport alone gets the Guzzle `MockHandler` advice. The client for `outbound_http` comes from `packages`, not from the framework. Child processes, polling and retry back-off have their own advice: check the failing request or the condition being waited for first. Polling while the case's own child processes run lasts as long as they do, so its advice is about the children, not the interval or a fake clock.

### From `dawdle/1`

`dawdle/1` listed up to ten entries per case-level signal kind, several of them for time that Level 1 already shows. In `dawdle/2`:

| `dawdle/1` | `dawdle/2` |
| --- | --- |
| `signals.<kind>` lists, top 10 per kind | `findings`, aggregated by kind and location; no truncation |
| `first_site`, `first_nonfactory_hash_site` | `site`, plus `packages` |
| `recommendation` | `advice` |
| `sql_lock_or_stall` | `slow_sql` |
| `request_repeated_reads`, `body_repeated_reads`, `factory_repeated_reads` | `repeated_reads` with `scope` |
| `repeated_sql` | removed: identical statements are `repeated_reads`; other repeats were noise |
| `hashing`, `factory_hash` | `password_hashing` with `scope` `app` or `factory` |
| `gc`, `gc_thrashing` | `gc_thrashing`; plain GC time is only the layer |
| `wait_or_spawn`, `redis`, `crypto_kdf`, `mailer`, `blade`, `bus`, `filesystem_scan` | `hotspot` with that `layer` and the call's `site` |
| `kernel`, `eloquent`, `faker`, `mockery`, `prophecy`, `cake_orm`, `cake_fixtures`, `fixtures`, `factory`, `laravel_boot`, `database_reset` | removed: they only repeated a layer; a layer holding 10% of case time and unexplained is a layer `hotspot` |
| `memory_retention.scope` | `retained_over` in the examples |
| `sleep.first_site` | `site`, `packages` |

Per-case thresholds are gone with the lists: a case no longer needs `min_ms` on its own to count. Update consumers: read `findings` instead of `signals`, and `exposed_ns`, `cases` and `files` on the finding itself.

## Semantics and limits

- Exposed time is the time at stake, not a saving. Findings overlap; do not sum
  them.
- A finding is the sum of every contributing case. A finding's `examples` are
  the three heaviest of them, not a sample of the rest.
- `growing_managed_set` is a witness (16+ scans, at least doubling, mostly
  revisits, linear fit), not proof of complexity. A factory `repeated_reads`
  covers all factory PDO time and does not prove N+1.
- A clipped case (`clipped_tests > 0`) overflowed a bounded table, and only the
  findings that read that table are left out for it; `clipped_limits` says
  which, and the terminal warns. Past 4,096 distinct SQL statements
  (`sql_templates`): scoped and factory `repeated_reads`. Past 32,768 Doctrine
  scans or object handles from 262,144 (`managed_scans`): `growing_managed_set`
  and `heavy_identity_map`. Past 64 factory classes, or a class name over 255
  bytes (`factory_classes`): `factory_cascade`, whose root class is unknown
  (`factory_profile` keeps the counts). Past 64 distinct lifecycle hooks in
  one case (`lifecycle_hooks`): `shared_lifecycle`. Every other finding stays.
  Past 32 callers of `gc_collect_cycles()` in one case (`gc_callers`): only the
  `explicit_gc` of the callers past them; their calls and time stay in the totals.
- `process` measures selected waits and spawn calls in the current case, not child execution time. In worker mode a child running cases can contribute its own trace.
- Each finding keeps only its three heaviest examples; metrics are aggregated per file while reading, in a single pass.
- Paths are reported relative to the working directory. Reports contain no SQL
  text, SQL hashes, parameters, URLs, credentials or dataset values. Findings
  name Composer packages, never vendor paths. A private package's name
  (`acme/internal`) therefore appears in the local report: review it before sharing.

### Runtime and waits

`site` is optional (see [Location](#location)). `spawns`
counts `proc_open` and synchronous command calls (`exec`, `shell_exec`,
`system`, `passthru`), not successful children. No command arguments leave
the observer. Synchronous commands retain their `Wait` event.

`sleep.pattern` is `polling` with three or more sleeps, a poll, a process
wait or launch in the same case, or a PDO statement executed **between**
sleeps. Otherwise it is `fixed`. This is a conservative hint: check for
synchronization before replacing delays with a fake clock. `max_sleep_ns`
measures the longest observed call, not the requested delay.

`http_retry` takes precedence when retry back-off (see `outbound_http`)
accounts for at least half of the sleep layer and the case shows no child
process: no spawn, no process wait and no poll other than waiting for an HTTP response. A
client library is retrying a failing request, for example an unreachable host
or a credentials or metadata lookup; find that request before changing delays.
A sleep called from the test or application between two requests stays
`fixed` or `polling`.

`gc_collected` sums positive returns from Zend's cycle collector, including
implicit runs. A case counts for `gc_thrashing` with at least ten collections
that PHP started on its own, or at least three with fewer than 100 collected per
call on average. Its time, `gc_calls` and `gc_collected` are only those of these
collections; up to 0.9.0 they included the ones that code asked for. Collection
time that does not qualify is only in the `gc` layer. High frequency or low yield
is a reason to check live references, not to disable GC.

`explicit_gc` is the collections that PHP code asked for by calling
`gc_collect_cycles()`; no collection is in both kinds. `totals.gc_calls`, the
`GC` event and the `gc` layer count all of them. A library that calls it is named by
its package and is one finding for the suite, whatever line of the tests led
to it. Up to 32 callers
per case are told apart; past them who asked is lost, never how much, and
`clipped_limits` says so (`gc_callers`).
A requested collection takes its time whether there is garbage or not, so it says
nothing about retained memory. `totals.explicit_gc_calls` and
`totals.explicit_gc_ns` count every requested collection, whoever asked. Those without
a finding stay in the `gc` layer: when it is a hotspot it carries
`explicit_gc_ns` too, and if code asked for at least half of it, its advice gives
that share instead of "No specific cause found.". Symfony is the common case:
since October 2026 (7.4.22 in the 7.4 branch), `KernelTestCase` and `KernelBrowser` collect after every
kernel shutdown, on purpose, so that services in reference cycles are destroyed
then; from 8.2 they do it only when enough possible garbage has built up.

`mem_retained_bytes` sums **end minus start** Zend memory usage across valid
cases, including teardown. A release can make this negative. It is not RSS
and excludes changes between cases. `peak_mem_bytes` is the maximum Zend
high-water mark seen at case end, which may have been set by an earlier case.
A file's cumulative `mem_retained_bytes` can exceed `peak_mem_bytes`: for
example, two workers can each retain memory, or cleanup between cases can
release it without reducing the sum. It is not a simultaneous footprint.
`peak_increase_bytes` is the largest positive increase in that mark during
one case. Dawdle does not reset the application's peak counter; an exact local
peak below a previous high is not observable from these samples.

`memory_retention` skips the first invocation, container compilation and
cases with 50+ autoload calls to reduce cold-start noise. It is decided once
all of a file's cases are in, on the file's **net** growth: the signed sum of
its eligible cases, so a block one case retains and a later case releases
does not count. A file qualifies when one case grew by at least 4 MiB and the
file still keeps 4 MiB (`retained_over: case`), or when it keeps 16 MiB with
no such case (`retained_over: file`). One finding per file, with its largest
contributor as the example and every eligible case in `cases`. Its
`exposed_ns` is the cycle collector's time in those cases, the only cost of
retained memory that Dawdle measures, never their wall time: memory kept while
a file waits 20 s on SQL weighs its GC time, not the 20 s. A qualifying file is
reported once that time across the suite reaches `--min-ms`; without any collector time it is not a finding,
and its growth stays in `files.*.mem_retained_bytes`.
Check caches, pending GC and references surviving teardown before inferring a leak.

### Suite patterns

- `over_booted_test` requires boot or database reset work with no observed
  statement, prepare, non-PDO driver-only activity, HTTP request or spawn.
  Laravel refresh, bootstrap and boot counts use the maximum to avoid counting
  nested phases three times. Check whether the test needs the container;
  the observer does not see every driver or HTTP client.
- `kernel_reboot_churn` needs at least five Symfony container initializations
  or Laravel application refreshes in one case (combined). Requests are
  allowed here: check lifecycle costs without sacrificing request isolation.
  When its cases built the Symfony container more times than the test
  processes that could run them (`container_builds`, compared with the fewer of
  the processes and the finding's cases; a cold cache builds once per process), the reboots are not the cause to fix: the advice is the container one of the
  `kernel` hotspot, since something invalidates the cached container.
- `heavy_identity_map` complements growth: four or more consecutive scans
  with at least 200 visits and at least 80% revisits **each**, in a case
  without detected growth. Look for redundant flushes after a large load.
- `shared_lifecycle` follows the test suite's own lifecycle hooks while setUp
  or tearDown runs: `setUp`, `tearDown` and every `setUp*` or `tearDown*`
  method of a test case class (Laravel's `setUp{Trait}` and `tearDown{Trait}`
  trait methods, base class helpers), `#[Before]` and `#[After]` methods, and
  closures bound to a test (Pest's `beforeEach` and `afterEach` in
  `tests/Pest.php`, `beforeApplicationDestroyed` callbacks), declared outside
  vendor code. A hook is its declaration (`site`; a trait's method keeps the
  trait's file), and its time is **net**: only while it is the innermost hook
  open, so a base class, the trait it calls and the leaf's own `setUp()` each
  get their own part. What a framework's own `setUp()` or `tearDown()` does
  (Laravel's, Testbench's, Pest's), and booting or resetting the database
  anywhere, is no hook's time, so a base class that only calls
  `parent::setUp()` keeps almost none. A closure called inside one of these
  hooks, such as a callback, stays part of it. It is a finding
  only when cases of at least two files run it: a hook of one file is that
  file's own setup, as `repeated_fixture_world` reports. `unused_db_cases`
  counts the `setup` cases where the hook ran SQL and the test body then ran
  no SQL statement, request or process. The finding ranks without the sleep,
  password hashing and manual schema resets (`TRUNCATE`, `DROP`, `CREATE`,
  `ALTER`) inside it (`nested_sleep_ns`, `nested_hash_ns`, `nested_reset_ns`),
  which `sleep`, `password_hashing` and `destructive_db_reset` report, and
  explains only `phase_ns` of its layer, so a hook whose time is SQL leaves the
  `pdo` layer to its own findings. Hooks called by hand from a test body, or
  inside a fiber, are not followed. `dawdle merge` only sees what each shard
  reported, so a hook (or a child factory) that each shard runs in one file
  only is not merged into a finding, as with `--min-ms`.
- `repeated_fixture_world` groups at least three cases of one file and class,
  across worker and isolated processes too, with the same nonempty counts of setup SQL operations, flushes, factory
  work and fixture loads. The setup portion outside observed framework boot
  and database resets must reach 70% of wall time in **each** case. Check `destructive_db_reset` before sharing fixtures. When the
  finding's `processes` reach its `cases`, each case ran in its own process
  and the advice is to make the setup cheaper, not to build it once. `phase`
  is `setup`; `cases` is the number of sharing cases and each example describes
  one setup shape, whose first case identifies it. `processes` counts the traces that contributed: with one process
  per case it equals `shared_cases`. At most eight patterns are tracked per file. Matching counts do
  not prove identical data. Share only immutable fixtures and verify isolation,
  especially when subprocesses may need committed state.

### Database and debug collection

`destructive_db_reset` counts manual `TRUNCATE` separately from `CREATE`,
`ALTER` and `DROP`. Classification checks one case-insensitive keyword followed
by whitespace, skipping up to 64 leading whitespace bytes, not comments or
later statements in a batch. It covers direct calls and native prepared
executions with a readable `queryString`, not preparation alone. Attempts can
fail or deliberately test migrations. Laravel refresh, migration, truncation
and rollback scopes, and Doctrine and Foundry resets, are excluded. `scope` is `body` when at least half of a case's
destructive time ran inside the test method (the test or the code under test
changing the schema, which no rolled-back transaction undoes) and `setup` when it ran in
`setUp()`, `tearDown()` or hooks; the advice differs accordingly, and a
Symfony recipe does not suggest `dama/doctrine-test-bundle` when the statements
already went through it (`packages`). A rolled-back transaction replaces
truncation, never `CREATE`, `ALTER` or `DROP`: on MySQL and MariaDB each of
them commits, so a `setup` reset with any of them (`ddl_ops`) is advised to create the
schema once and roll back only data, never to use a transaction or DAMA in place
of the schema changes. A spawn or observed process wait sets
`has_subprocesses`: check targeted cleanup rather than assuming a rollback
would be visible to children. Absence of a spawn is not proof of isolation.

`max_sql_op_ns` covers `PDO::prepare`, direct calls (`query` and `exec`),
statement executions and transactions (including recognized direct savepoints).
`total_sql_ops` in a `slow_sql` example counts these calls, even if they fail. A
prepare followed by one execution counts as two timed calls but only one
`sql_ops` operation. A blocked prepare alone can trigger the finding with zero
executions. Times exclude nested observed calls. A stall takes
at least 250 ms, and in a case the stalls together must account for at least
half the PDO layer; `--min-ms` then applies to the finding's suite total.
A slow schema operation is never a stall: it counts only for `destructive_db_reset`, or for the `database_reset` layer inside a database reset.
Check contention, timeouts and query plans; no lock is inferred from volume alone.

`profiler_in_test` identifies actual collection during tests, not the value of
an environment variable. `collectors` lists the observed events:
`SymfonyProfiler` (enabled `collect` or `saveProfile`), `DoctrineDebug`
(Symfony bridge `DebugDataHolder::addQuery`), `DoctrineLogger` (DBAL logging
middleware query, exec or statement execution) and `LaravelQueryLog`
(`logQuery` with query logging enabled). Nested PDO work and Laravel query
event dispatch (`QueryEvent`, layer `connection`) are not charged to the
profiler. Wrapper time is exposure, not the cost of the log append alone.
`totals.symfony_profiler_cases` counts valid cases with `SymfonyProfiler`
across collector combinations, before `--min-ms` filters findings. `merge`
sums this counter. If an older shard with valid cases lacks it, the merged
report omits it and makes no claim about the proportion of cases profiled.
If fewer than half the valid cases show `SymfonyProfiler`, check for explicit `$client->enableProfiler()` calls rather
than assuming collection is global. `DoctrineLogger` points to
`doctrine.dbal.logging`; `DoctrineDebug` points to `doctrine.dbal.profiling`.
Before disabling profiling, check for tests that read `getCollector('db')`:
an empty query list could make a query-budget assertion pass silently.

### Infrastructure boundaries

Each boundary below has a corresponding **exclusive** layer of the same name.
Its calls are measured with **inclusive** time across one case, including setup and
teardown. Within a boundary, nested calls count once for both time and
`calls`: for example, Laravel delegating a command to Predis is one operation.
`outbound_http` becomes a finding of its own; `redis`, `crypto_kdf`, `mailer`,
`blade`, `bus` and `filesystem_scan` become a located [`hotspot`](#hotspot)
(`layer` plus `site` and `packages`). `site` is the application caller of the
case's slowest call (see [Location](#location)). `nested_sleep_ns` is observed sleep inside those calls, for
example retry back-off inside a synchronous job: when it dominates, look at the
`sleep` and `outbound_http` findings before faking the boundary. The suite-wide `--min-ms` cutoff applies, so a single slow call can pass it.
No URLs, hosts, headers, Redis keys, payloads, addresses, cryptographic
inputs, scanned paths or search patterns are recorded.

- **`outbound_http`** (`OutboundHttp`): `curl_exec`, `curl_multi_exec`,
  Guzzle's stream handler and Symfony NativeResponse's open step. Multi-cURL
  calls are **pump iterations, not request counts**, and two cURL clients in one
  test are not told apart: their time is one finding, at one site. After `curl_multi_exec`,
  `curl_multi_select` time outside those calls also contributes to exposure
  (`multi_wait_ns`), and so does `stream_select` when every stream it waits on
  is an HTTP response opened by PHP's `http` or `https` wrapper, as Symfony's
  native client does (`stream_wait_ns`). Any client can own such a stream, so
  its wait is located where `stream_select` was called: it joins the requests
  made at that same site (also when neither has a known one), or is a finding
  of its own. Both are the `HttpWait` event, in this
  same layer; until 0.9.0 they were in `process` (`Poll`), where any other
  `stream_select` stays: child pipes, raw sockets and event loops, whose use
  Dawdle cannot tell.
  **Retry back-off** also contributes: a sleep of at least 1 ms (measured, not
  requested) with Guzzle, Symfony HttpClient, the AWS SDK or Laravel's HTTP
  client on the stack, after one transport call and before the next one
  (`retry_sleeps`, `retry_sleep_ns`; it stays in `sleep`). Shorter sleeps are
  multi-cURL pump waits, and a final back-off with no further attempt does not
  count. Retry loops in other code, and Guzzle's `delay` inside its stream
  handler (`nested_sleep_ns` only), are not recognized. This isn't full
  async latency or proof of a remote connection: even a failed, local or
  non-HTTP cURL operation can count. Check whether live transport is
  intentional before using `Http::fake()`, `MockHttpClient` or Guzzle's
  `MockHandler`.
- **`http_client`** (`HttpClient`, layer only): Guzzle `Client::send` and
  `transfer`, Laravel `PendingRequest::send` and Symfony Curl/Native client
  `request`. These calls alone, including fake or intercepted requests, never
  trigger `outbound_http`. Neither layer changes inbound `http_ns` semantics.
- **`redis`** (`Redis`): phpredis `Redis` methods other than underscored
  helpers, Predis `Client::executeCommand` / `executeRaw`, and Laravel Redis
  `Connection::command`. Client operations can include connection management
  or local work, not just server round trips. `flush_or_keys_ops` counts
  recognized `FLUSHALL`, `FLUSHDB` and `KEYS` method names, Laravel command
  names or standard Predis command classes. Raw command payloads aren't parsed.
- **`crypto_kdf`** (`CryptoKdf`): `openssl_pkey_new`, `hash_pbkdf2` and
  `sodium_crypto_pwhash`, separate from `password_hash` and `hasher`.
- **`mailer`** (`Mailer`): Laravel `sendSymfonyMessage` and Symfony
  `AbstractTransport::send`. Includes array/null transports, not a mere
  handoff to a queue. Consider `Mail::fake()` or a null transport if delivery
  isn't under test. Custom transports may bypass these hooks.
- **`blade`** (`Blade`): Laravel `CompilerEngine::get` and `BladeCompiler`
  `compile`, `compileString` and `render`. Check repeated view compilation
  before changing cache settings. Twig stays separate.
- **`bus`** (`Bus`): Laravel `dispatchSync`, `dispatchNow` and
  `SyncQueue::executeJob`. Check whether inline handlers are needed or
  `Bus::fake()` / `Queue::fake()` is appropriate. Symfony Messenger stays in
  `framework`.
- **`filesystem_scan`** (`FilesystemScan`): `scandir`, `glob`, Symfony Finder
  `getIterator` and `count`, `RecursiveDirectoryIterator` construction and
  `getChildren`, and `FilesystemIterator::rewind`. This is a lower bound for
  lazy traversal, not a timer around the loop body. Individual file reads and
  stat calls are not hooked. A framework's own scans while it boots are boot
  time (see `layers_ns`). Check for per-dataset directory walks.

### ORM and factories

**Possible application N+1.** Each outermost Laravel HTTP or Symfony BrowserKit
request in the test action stands alone (including redirects followed inside
that call). If several qualify, the one with the
most repeated-read time supplies all fields; each case contributes one read per scope to the `repeated_reads` finding for its `scope` (`request` or `body`) and `site`. `body` covers the rest of PHPUnit's `runTest`,
never the request itself. Neither includes observed setup, teardown, factories,
fixtures or database resets. Repetitions across separate requests do not count
together. `site` is the first application caller found when the leading
template crosses the threshold or takes the lead; `peak_select_count` is the highest repeat count over the contributing cases. Check loops on that endpoint or
in the test action and compare eager loading (`with()` or `JOIN FETCH`) if they load a relation. Repeated
reads are evidence, not proof: intentional polling can look the same. Statements
match by their exact text, so a prepared one is the same SELECT whatever values
it binds, and Dawdle does not know whether they differ or map to an association.
For `body`, `polling_cases` counts contributing cases with a `polling`
sleep pattern, even if the sleep is below `--min-ms`. It does not prove
that the reads and sleeps are in the same loop. Check for a readiness wait
before batching those queries.

**Lazy loading.** This is a separate, case-wide finding (`lazy_loading`), even for one sufficiently
slow load. `events.LazyLoad` measures Eloquent `getRelationshipFromMethod`;
`events.DoctrineLazyLoad` (layer `orm`) measures `PersistentCollection::doInitialize`
and `BasicEntityPersister::loadById` called directly from `ProxyFactory` (ORM
2.20 and 3). A second-level cache or a custom persister can bypass the proxy hook.
Already hydrated collections and ordinary `find()` calls are not proxy loads.
`calls` counts observed resolutions, not SQL statements; `exposed_ns` counts
nested intervals only once. `site` is the application caller with the most
lazy-load time in the case. When a method on a Doctrine ghost triggers its
own initialization (VarExporter or native lazy objects), the site is the
application caller of that method when available. The same 64-frame walk
collects intervening packages, including those calling the getter. Direct property reads keep
their own site.

**Flat factory loops.** `factory_loop` groups cases by test file. With no
nested calls, all top-level builds are independent. With one nested call,
exactly one root built a child: subtract that root and its entire time
(`cascade_ns`). Cases with two or more nested calls belong to cascade
analysis instead. At least 20 independent builds in a case qualify; their
time (`inclusive_ns - cascade_ns`) must still reach `--min-ms` across the
file. `merge` sums the builds and time and keeps the largest `max_builds`;
`diff` compares exposure by file. This measures calls, not loop syntax:
Laravel `count(25)->create()` is one call, Foundry `many(25)->create()`
fans out to 25. Check how many objects the assertions need and whether
persistence can be batched without skipping necessary model events. `make()`
and `raw()` need not persist anything. When factories hash passwords, check
`password_hashing` first: its time can be part of the loop. The per-case hash
counter cannot separate flat builds from a cascading root, so the loop's
ranking does not subtract it.

**Factory cascades.** A root is depth 1. A factory building another factory
inside it adds one level. A chain of three (`top_level: 1`, `nested: 2`,
`max_depth: 3`) or repeated children can flag a case. The finding's `factory` is the root class whose own top-level builds spent the most time building other factories in each case, never a heavier flat build beside them, so cascades from different roots are separate findings. Counts cover the whole
case; unrelated flat builds don't contribute to `exposed_ns`. `by_class` maps
factory classes to `calls`, `top_level`, `nested` and `inclusive_ns`; nested
times overlap across classes, but recursion within one class counts time once.
Inspect implicit relations and try `for()`, `recycle()` or shared fixtures
where isolation allows.

These are **logical calls, not inserted rows**. Laravel `create`, `make` and
`raw` count, but delegation (`create` calling `make` or reapplying state) does
not add depth. A Laravel `count(3)->create()` is one root. Foundry object
factories count each individual `create` (`many(3)` has three roots), not
collection wrappers, persistence helpers or `save`. Existing raw `Factory`,
`FactoryItem` and `Foundry` events retain their own semantics. Factory reads that repeat a SELECT 5+ times are `repeated_reads` with `scope` `factory` and no `site`. The profile is
limited to 64 classes per case and 255 bytes per class name; exceeding either
limit clips the case but keeps the aggregate counts and depth. Anonymous and
eval-defined classes share `<anonymous>`.

`sql_ops` counts PDO execute, query and exec, and their `mysqli` equivalents (excluding recognized direct savepoint commands). Template calls count prepare, query and exec. A `mysqli` statement keeps the template and kind it was prepared with (`mysqli::prepare`, `mysqli_stmt::prepare`, `mysqli_prepare`, `mysqli_stmt_prepare`), since it has no `queryString` to read at execute; one built with `new mysqli_stmt($link, $sql)` is a timed `Prepare` that counts its template too, while `new mysqli_stmt($link)` (or a `null` query) only initializes the statement, as `stmt_init` does. `mysqli_result` fetches have no template. Multiple executions of an already prepared statement do not increase its template count. In-memory hashes can collide. SELECT detection ignores leading whitespace but not comments; exact template matching does not normalize whitespace or variable SQL literals. Only native `password_hash` inside actual factory frames counts as `password_hashing` with `scope` `factory`. PHP evaluates arguments before entering a method.

The observer retains up to 32,768 scans and 4,096 distinct SQL identities per case and tracks handles below 262,144. A growing managed set requires at least 16 positive scans, a last-quarter median at least twice and at least 16 above the first-quarter median, positive slope, R² ≥ 0.80 and at least 70% estimated revisits. A sharp drop or a zero splits the run. Handles can be reused.

## Terminal summary

The CLI prints one problem to start with, then the rest in less detail. It is plain text without color, so it looks the same in a terminal, a CI log or an issue. Prose wraps at 80 columns; paths never do. Everything it leaves out is in the JSON report, which `--out` saves.

The repository's Laravel integration test (`tests/integration/LaravelSuiteTest.php`, 7 tests, PHP 8.4.29), run with `--min-ms 0` from `tests/projects/modern`, which is why paths start with `../../`. After the PHPUnit lines:

```text
Dawdle: 7 tests, 538 ms in tests, 674 ms in total, runner exit 0

START HERE
  Similar setup repeated in 4 tests: 404 ms, 75.1% of test time
  4 tests in 1 file

  Open     ../../integration/LaravelSuiteTest.php
  Seen in  ../../integration/LaravelSuiteTest.php::testFixtureCount
  Try      Several cases build the same setup. If they only read it, seed it
           once: with RefreshDatabase, protected bool $seed = true seeds during
           the one-time migration.

THEN
   1.3%  App boots in tests that may not need them (7 ms)
         ../../integration/LaravelSuiteTest.php::testBootOnly
  <0.1%  Tables created, changed or emptied around tests (<1 ms)
         ../../integration/LaravelSuiteTest.php:54

SLOWEST TESTS
  125 ms  ../../integration/LaravelSuiteTest.php::testFixtureCount (PHP CPU 121 ms)
  100 ms  ../../integration/LaravelSuiteTest.php::testFixtureFirstCase (PHP CPU 99 ms)
  100 ms  ../../integration/LaravelSuiteTest.php::testFixtureSecondCase (PHP CPU 98 ms)

WHERE TEST TIME WENT
  Eloquent 33.6%, Laravel factories 21.7%, class loading 21.3%, SQL 10.1%,
  Laravel database layer 5.8%
  PHP used 518 ms of CPU in 538 ms of test time.
  No specific cause found for class loading.
  Database drivers: sqlite

Times can overlap. They show where to look, not how much you will save. Advice
for every finding is in the JSON report (--out FILE).
```

In this order:

1. **Totals:** valid tests, time inside them (`totals.wall_ns`), total runner time (`runner_ns`) and the runner's exit status, which can be 0 when [Dawdle exits with 2](usage.md#exit-status). With several test processes, how many ran tests.
2. **Warnings**, before anything is read from the times: a partial report, tests left out (counted by reason; `excluded` names the first ten), tests that went over a counting limit and the findings that miss them, database activity without PDO or `mysqli` statements, and work [outside the tests](#outside-cases) when it is at least 1 s and 10% of the observed time.
3. **`START HERE`:** always `findings[0]`, so a person and an agent start at the same place. It has the problem, its time and share of test time, how many tests and files it affects, and the whole advice. `overlaps other findings` means that the time it ranks by, without the sleep, flush scans, hashing or resets inside it or the part of a layer that findings already explain, is at most 80% of its exposure.
   - `Open` is the first of these that the finding has: its `site`, its `file`, the heaviest of its `top_files`, or its first example's `site` or test.
   - `Seen in` is the first example, the one with most time, unless `Open` already names it.
   - A layer that no finding explains (it has `top_files`) says `Cause    No specific cause found.` and how much of the time its heaviest file holds. Its advice is under `Check` instead of `Try`.
4. **`THEN`:** the next five findings with a known cause, in the JSON's order and without their advice. If `START HERE` has no known cause, it says that these follow. The first `repeated_reads` with ten or more repeats after those is added too, with the reason: a slower database makes it cost more. `overlaps other findings` explains why a larger share can come after a smaller one.
5. **`SLOWEST TESTS`:** the three slowest, with the [CPU](#cpu-time) that PHP used in each: much less than its time means that PHP mostly waits. The rows of a parametrized test look the same here; `case_index` tells them apart in the JSON.
6. **`WHERE TEST TIME WENT`:** the five layers with most time, which count time once; the layer hotspots without a known cause, other than the one in `START HERE`; the suite's [CPU time](#cpu-time), saying when a database server's is missing from it; and the database drivers.
7. How many findings are only in the JSON report, and the time of the largest of them. Layers named under `WHERE TEST TIME WENT` are not counted.

Without findings, `Nothing above N ms stands out.` takes the place of `START HERE` and `THEN`. If every test was left out, the summary ends after the warnings.

Shares are of the time inside tests. Findings overlap, so they can add up to more than 100% and are **not promised savings**. Try one change, then compare unprofiled runs with the same cases, assertions and isolation guarantees.

For `repeated_reads`, the number is the peak across all contributing cases. The example is chosen by time, not count, so it can have fewer: see its `peak_select_count`. For `memory_retention`, the time is the garbage collector's; retained bytes are in the example, and a file's `mem_retained_bytes` sums net changes across cases, so it can exceed `peak_mem_bytes`. A `filesystem_scan` without an application site points to boot, cache or bundle configuration rather than assuming a test builds a file list.

`--out` creates a new file under the caller's umask, including for `merge`
and `diff`. Use `umask 077` for a private report. Temporary traces remain
private regardless of that setting.

### Names in the terminal

The terminal uses plain names. A `factory_cascade` adds its factory's class, without the namespace unless two on screen would read the same. The JSON keeps its own, which are the ones to use in scripts and to search this page.

| Finding in the JSON (`scope`) | In the terminal |
| --- | --- |
| `dataset_churn` | Setup repeated for every data set |
| `destructive_db_reset` (`setup`) | Tables created, changed or emptied around tests |
| `destructive_db_reset` (`body`) | Tables created, changed or emptied inside tests |
| `explicit_gc` | Garbage collection requested N times by PACKAGE |
| `factory_cascade` | Factories building related records |
| `factory_loop` | Many separate factory builds in one test |
| `gc_thrashing` | Frequent garbage collection |
| `growing_managed_set` | Doctrine flushes scanning more and more entities |
| `heavy_identity_map` | Doctrine flushes rescanning many entities |
| `hotspot` | The name of its `layer`, from the next table |
| `kernel_reboot_churn` | App booted several times in one test |
| `lazy_loading` | Related records loaded one at a time |
| `memory_retention` | Memory kept between tests |
| `outbound_http` | Outbound HTTP requests |
| `over_booted_test` | App boots in tests that may not need them |
| `password_hashing` | Password hashing |
| `profiler_in_test` | Debug data collected during tests |
| `repeated_fixture_world` | Similar setup repeated in N tests |
| `repeated_reads` (`body`) | Same SELECT repeated up to N times in one test |
| `repeated_reads` (`request`) | Same SELECT repeated up to N times in one request |
| `repeated_reads` (`factory`) | Same SELECT repeated up to N times in one test, from factories |
| `shared_lifecycle` (`setup`) | Shared setUp() code |
| `shared_lifecycle` (`teardown`) | Shared tearDown() code |
| `sleep` | Tests sleeping |
| `slow_sql` | SQL calls of 250 ms or more |

| Layer in the JSON | In the terminal |
| --- | --- |
| `managed` | Doctrine change tracking |
| `scan_other` | Doctrine change tracking (other) |
| `recompute` | Doctrine change sets |
| `orm` | Doctrine ORM |
| `pdo` | SQL |
| `dbal` | Doctrine DBAL |
| `profiler` | debug collection |
| `kernel` | Symfony kernel boots |
| `foundry` | Foundry factories |
| `alice` | Alice fixtures |
| `data_fixtures` | Doctrine fixtures |
| `fixture_convention` | fixture code |
| `process` | child processes |
| `gc` | garbage collection |
| `hasher` | password hashing |
| `twig` | Twig templates |
| `framework` | Symfony serializer, validator and messenger |
| `laravel_app` | Laravel app boots |
| `database_reset` | database resets |
| `eloquent` | Eloquent |
| `connection` | Laravel database layer |
| `factory` | Laravel factories |
| `cake_orm` | CakePHP ORM |
| `cake_db` | CakePHP database layer |
| `cake_fixtures` | CakePHP fixtures |
| `autoload` | class loading |
| `setup` | setUp() code |
| `body` | code in the test methods |
| `teardown` | tearDown() code |
| `request` | requests to the app |
| `http_client` | HTTP client code |
| `other` | other code |
| `outbound_http` | outbound HTTP |
| `redis` | Redis |
| `crypto_kdf` | key generation |
| `mailer` | sending mail |
| `blade` | Blade views |
| `bus` | jobs run inline |
| `filesystem_scan` | directory scans |

`sleep`, `mockery`, `prophecy` and `faker` keep their names.
