# Dawdle report

When profiling, `--format json` writes a single `dawdle/1` document to stdout. `--out` saves the same document. Treat fields as additive within this schema. Check the runner exit status and whether any cases were excluded before drawing conclusions. The CLI and JSON are the public interface; the native trace formats are internal.

To aggregate CI shards into another `dawdle/1` report, use [`dawdle merge`](merge.md). To compare two saved reports without the native module, use [`dawdle diff`](diff.md). Its output has a separate schema, `dawdle-diff/1`.

## JSON contract

```json
{
  "schema": "dawdle/1",
  "php": "8.3.6",
  "runner_exit": 0,
  "runner_ns": 38000000,
  "min_ms": 10.0,
  "scope": "TestCase::run in the serial runner process",
  "partial": false,
  "incomplete_processes": 0,
  "totals": { "tests": 1, "invalid_tests": 0, "wall_ns": 20000000, "...": "other metrics" },
  "excluded": [],
  "slowest": [{ "file": "tests/FooTest.php", "method": "testFoo", "case_index": 1, "wall_ns": 20000000 }],
  "files": { "tests/FooTest.php": { "...": "metrics of that file" } },
  "signals": { "sleep": [ { "file": "...", "method": "...", "case_index": 1, "exposed_ns": 12000000 } ] }
}
```

- `runner_exit` is the test command's status. `runner_ns` measures the entire command, including bootstrap and teardown, not the module build.
- `min_ms`: inclusive minimum for **all** signals (default 10). Zero includes any positive exposure. `signals` and `files` are objects even when empty.
- `totals.tests` counts valid observed invocations of `TestCase::run`, not
  declared tests or passing tests. Add `totals.invalid_tests` (excluded
  invocations) for the full observed count. A case marked skipped or incomplete
  **inside** `run` can still count as valid.
- If a suite requirement or `setUpBeforeClass` skips a class **before** `run`,
  those cases appear in neither count, even if PHPUnit includes them in its
  summary. Zero invalid cases does not establish full coverage. To investigate
  a mismatch, check the runner's skip reasons (`--display-skipped` on PHPUnit
  10+) and individual JUnit `<testcase>` nodes rather than summing nested suites.
- `excluded` contains the first ten as `case_index`, `file`, `method` and `reason` (`fiber`, `stack`, `depth`, `aborted` or `process_isolation`). Excluded cases contribute no timing or signal data. With no valid cases, totals contain only the basic counts, wall time and empty layers; Dawdle still writes the report but exits with the runner's failure status, or 2 if the runner succeeded. A case that calls `exit()` or ends in a fatal error is excluded as `aborted`.
- `partial` is `true` when `incomplete_processes` test processes stopped before finishing, for example after a CI timeout (`SIGTERM`), the OOM killer (`SIGKILL`) or Ctrl-C. The report keeps every case those processes completed; the case running at the stop is missing. Dawdle writes the report and exits with the runner's status, or 2 if the runner still succeeded (a coordinator can hide a dead worker). With `pcntl` in the PHP running Dawdle (Dawdle loads a shared `pcntl` module itself), a `SIGTERM` or `SIGINT` sent only to the controller is forwarded to the runner, and a signal sent to the whole process group (CI cancellation, Ctrl-C) no longer stops Dawdle before it writes the report. Without any completed case there is no report. A malformed trace is an error, not a partial report.
- `slowest` lists up to ten valid cases by `wall_ns` descending. Indices are 1-based in trace order **including exclusions**, so repeated invocations remain distinguishable without exporting dataset values.
- `scope`: by default, `TestCase::run` in one serial runner. For `php artisan test`, this is the PHPUnit or Pest child, not Artisan. `runner_ns` and `runner_exit` still describe the entire Artisan command.
- `files`: keyed by path relative to the working directory (using `../` for external paths), sorted by `wall_ns` descending.
- `totals` and each `files` entry share these valid-case metrics. Sums, except the
  `*peak*` and `max_*` values, which are maxima:
  - `tests`, `wall_ns`, `setup_ns`, `http_ns`, `clipped_tests`, `pest_tests`, `db_without_pdo_tests` (database-layer activity without observed PDO statements)
  - `layers_ns`: exclusive ns per layer (`managed`, `orm`, `pdo`, `kernel`,
    `hasher`, `sleep`, `process`, `gc`, `profiler`, `factory`, `mockery`, `setup`, `body`, `teardown`, `request`, `other`, ...).
    Layers sum exactly to `wall_ns`.
  - `events`: per event `calls` and `inclusive_ns`. Inclusive times overlap and
    must not be added together.
  - SQL: `sql_ops`, `sql_template_calls`, `sql_distinct_per_case_sum`,
    `sql_repeats`, `peak_template_count`, `max_sql_op_ns`, `stalled_sql_ops`,
    `stalled_sql_ns`, `ddl_ops`, `truncate_ops`, `reset_pdo_ns`. Only counts
    and timings; no SQL text, hashes or parameters.
  - Managed set: `scans`, `visits`, `revisited`, `flushes`, `growth_ns`,
    `growth_cases`.
  - `setup_ns` includes `setUp` and per-test `#[Before]` hooks dispatched by
    PHPUnit, including time in nested calls. `setup_sql_ops` and `setup_flushes`
    exclude observed boot and Laravel database reset work. `#[After]` hooks join
    `tearDown` in teardown. Calling an attributed helper directly from the test
    body does not start a hook phase.
  - Runtime: `sleeps`, `max_sleep_ns`, `spawns`, `gc_calls`, `gc_collected`,
    `mem_retained_bytes` (signed), `peak_mem_bytes`, `peak_increase_bytes`.
  - Other counters: `kernel_inits`, `fixtures_inclusive_ns`.
  - Factories: `factory_sql_ops`, `factory_peak_template_count`,
    `factory_peak_select_count`, `factory_pdo_ns`, `factory_hash_ns`.
    When logical factory builds were observed, `factory_profile` contains
    `calls`, `top_level`, `nested`, `max_depth`, `inclusive_ns` (all roots)
    and `cascade_ns` (roots with at least one nested build).

### Parallel runners

Dawdle selects worker collection for `vendor/bin/paratest`, Pest and
`php artisan test` with `--parallel` / `-p`, and PHPUnit with
`--process-isolation` or `processIsolation="true"` in its configuration. Leave these flags **after** the runner. The CLI keeps
the ordinary PHP ini scan list and appends a private directory via
`PHP_INI_SCAN_DIR`. Each PHP CLI child must use a compatible PHP binary,
inherit that environment and wait for its own workers. No global ini changes
are needed.

- `workers` is the number of traces with observed cases, **not** the requested
  concurrency. A coordinator or helper that never runs a case creates no trace.
  A fresh process per test can mean many workers without any concurrency.
- `runner_ns` measures the outer command, including worker startup and waits,
  not post-run aggregation. `totals.wall_ns` **sums** valid case times across
  processes; it can exceed `runner_ns`. The exclusive layers still sum exactly
  to `wall_ns`. Peak memory is the largest observed peak, not combined RSS.
- `case_index` follows trace order within a worker, offset by all preceding
  traces (filename order), not a global timeline. File totals and fixture
  patterns are combined; warm-up exclusions and memory series stay process-local.
- Every test process, serial or not, opens a private file (`0600`) on its
  first case under `DAWDLE_SPOOL_DIR` (`0700`) and appends each case when it
  ends. A process that stops early leaves a trace without footer: its completed
  cases count and the report is `partial`. Missing headers, malformed records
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
was exercised with PHPUnit 9.6 and 11.5. Cases skipped before a child starts
may be absent. Without the flag, Dawdle reads only the `processIsolation`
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
  "max_wait_ns": 44100000000, "max_wait_site": "tests/bootstrap.php:12" }
```

- `wall_ns` runs from module startup to request shutdown, minus valid and
  excluded case time and Dawdle's own trace writes. The phases split it by
  **position**, not cause: before the first case, between cases and after the
  last; they sum to `wall_ns`.
- `layers_ns` uses the case layers and sums exactly to `wall_ns`. Time with no
  observed call open is `other`. `events` has per-event `calls` and
  `inclusive_ns`, as for cases. Beyond 256 nested observed calls, deeper
  calls are charged to their observed ancestor.
- `sql_ops` counts PDO executions and direct statements. `spawns` counts
  `proc_open` and synchronous commands. `max_wait_ns` is the longest outermost
  process wait (`proc_close`, `pcntl_waitpid`, Symfony `Process::wait` or a
  synchronous command); `max_wait_site`, when known, its first non-vendor
  caller. No command, argument or SQL is recorded.
- With workers, `outside` **sums** the processes that ran cases, valid or
  excluded, including each isolated child's bootstrap, and keeps the site of
  the slowest wait. It can exceed `runner_ns`. A coordinator, or an isolation
  parent that hands every case off, contributes nothing; its waiting time
  during a handoff is never counted. `dawdle merge` does not combine it.
- The terminal shows the phases and the three largest layers when `outside`
  is at least 1 s and 10% of observed time (outside plus cases).

### Signals

Signal kinds and layers are additive within `dawdle/1`. Older reports may
lack them. A missing signal does not imply that the operation never occurred.
If using a manually built module via `DAWDLE_SO`, rebuild it with the matching
sources after upgrading.

Each kind maps to a list of at most 10 entries, ordered by `exposed_ns`
descending (ties keep trace order). Entries have `file`, `method`, `case_index`
(1-based, in trace order) and `exposed_ns`, plus kind-specific fields:

| Kind | Exposed time | Extra fields |
| --- | --- | --- |
| `growing_managed_set` | scan time of a steadily growing set | `scans`, `visits` |
| `sleep` | sleep layer | `pattern` (`fixed`, `polling` or `http_retry`; more values may be added), `calls`, `max_sleep_ns`, `spawns_in_case`, `first_site`, `recommendation` |
| `wait_or_spawn` | process layer | `spawns`, `first_site` |
| `gc`, `gc_thrashing` | GC layer | `gc_calls`, `gc_collected`, `collected_per_call`, `thrashing`, `peak_mem_bytes` |
| `memory_retention` | affected case wall time or sum of eligible case times in a file | `scope`, `retained_bytes`, `peak_mem_bytes`, `cases` (file only) |
| `over_booted_test` | kernel, Laravel app and database reset layers | `boots`, `database_reset_ns`, `requests`, `sql_ops` |
| `kernel_reboot_churn` | kernel and Laravel app layers | `kernel_inits`, `app_refreshes`, `requests` |
| `heavy_identity_map` | managed time in the costliest run of heavy revisits | `scans`, `peak_visits`, `revisit_pct` |
| `repeated_fixture_world` | combined scenario setup time | `phase`, `shared_cases`, `processes`, `setup_sql_ops`, `setup_flushes`, `has_subprocesses` |
| `destructive_db_reset` | PDO time of manual DDL and truncation attempts | `ddl_ops`, `truncate_ops`, `has_subprocesses`, `first_site`, `recommendation` |
| `sql_lock_or_stall` | time in stalled PDO operations | `max_sql_op_ns`, `stalled_ops`, `total_sql_ops`, `first_site` |
| `profiler_in_test` | profiler layer | `collectors`, `calls`, `recommendation` |
| `repeated_sql` | all PDO time, when one exact template occurs 10+ times | `peak_template_count` |
| `request_repeated_reads`, `body_repeated_reads` | all PDO time in the matching scope, when one SELECT template occurs 5+ times | `scope` (`request` or `body`), `peak_select_count`, `sql_ops`, `first_site` (if known) |
| `lazy_loading` | inclusive time resolving Eloquent relations and initializing Doctrine collections or proxies | `calls`, `first_site` (if known) |
| `kernel`, `eloquent`, `mockery`, `prophecy`, `faker`, `cake_orm` | the layer | |
| `hashing` | hasher layer | `first_nonfactory_hash_site` (if known) |
| `outbound_http` | observed transport, including multi-cURL waits and retry back-off | `calls`, `nested_sleep_ns`, `multi_wait_ns`, `retry_sleeps`, `retry_sleep_ns`, `first_site` (if known) |
| `redis` | inclusive client operations | `calls`, `nested_sleep_ns`, `flush_or_keys_ops`, `first_site` (if known) |
| `crypto_kdf`, `mailer`, `blade`, `bus`, `filesystem_scan` | inclusive boundary time | `calls`, `nested_sleep_ns`, `first_site` (if known) |
| `fixtures` | largest inclusive fixture event | |
| `laravel_boot`, `database_reset` | largest inclusive event | `database_reset`: `events` |
| `factory`, `cake_fixtures` | inclusive event time | |
| `factory_hash` | factory hashing | `first_site` (if known) |
| `factory_repeated_reads` | all factory PDO time, when 5+ selects of a template | `peak_select_count`, `factory_sql_ops` |
| `factory_cascade` | inclusive time of roots with children, when the case has 2+ nested calls | `top_level`, `nested`, `calls`, `max_depth`, `by_class` |

## Semantics and limits

- Exposed time is the time at stake, not a saving. Signals overlap; do not sum
  them.
- `growing_managed_set` is a witness (16+ scans, at least doubling, mostly
  revisits, linear fit), not proof of complexity. `factory_repeated_reads`
  covers all factory PDO time and does not prove N+1.
- A clipped case (`clipped_tests > 0`) hit a counter limit: its growth, scoped
  reads, lazy-loading, cascade and suite-pattern signals are excluded and the
  terminal prints a warning.
- `process` measures selected waits and spawn calls in the current case, not child execution time. In worker mode a child running cases can contribute its own trace.
- Signal storage is bounded: only the best 10 entries per kind are kept; metrics are
  aggregated per file while reading, in a single pass.
- Paths are reported relative to the working directory. Reports contain no SQL
  text, SQL hashes, parameters, credentials or dataset values.

### Runtime and waits

`first_site` is optional: the first available non-vendor caller (`file:line`)
within 64 frames, skipping eval and generated Doctrine proxy paths. `spawns`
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
process: no spawn, no process wait and no poll beyond multi-cURL waits. A
client library is retrying a failing request, for example an unreachable host
or a credentials or metadata lookup; find that request before changing delays.
A sleep called from the test or application between two requests stays
`fixed` or `polling`.

`gc_collected` sums positive returns from Zend's cycle collector, including
implicit runs. `gc_thrashing` requires at least ten collections, or at least
three with fewer than 100 collected per call on average. Both `gc` and
`gc_thrashing` respect the same GC-time minimum. High frequency or low yield
is a reason to check live references, not to disable GC.

`mem_retained_bytes` sums **end minus start** Zend memory usage across valid
cases, including teardown. A release can make this negative. It is not RSS
and excludes changes between cases. `peak_mem_bytes` is the maximum Zend
high-water mark seen at case end, which may have been set by an earlier case.
`peak_increase_bytes` is the largest positive increase in that mark during
one case. Dawdle does not reset the application's peak counter; an exact local
peak below a previous high is not observable from these samples.

`memory_retention` skips the first invocation, container compilation and
cases with 50+ autoload calls to reduce cold-start noise. It flags at least
4 MiB of net growth in a case, or 16 MiB across eligible cases of one file
when no individual case qualifies. The file entry names the largest contributor.
Like other signals, ranking and `--min-ms` apply to exposed **time**, not bytes.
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
- `heavy_identity_map` complements growth: four or more consecutive scans
  with at least 200 visits and at least 80% revisits **each**, in a case
  without detected growth. Look for redundant flushes after a large load.
- `repeated_fixture_world` groups at least three cases of one file and class,
  across worker and isolated processes too, with the same nonempty counts of setup SQL operations, flushes, factory
  work and fixture loads. The setup portion outside observed framework boot
  and Laravel database resets must reach 70% of wall time in **each** case.
  Schema rebuilds in other hooks (such as Foundry's `ResetDatabase`) can
  qualify too. Check `destructive_db_reset` before sharing fixtures. `phase`
  is `setup`; counts describe one occurrence and the first case identifies
  the group. `processes` counts the traces that contributed: with one process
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
and rollback scopes are excluded. A spawn or observed process wait sets
`has_subprocesses`: check targeted cleanup rather than assuming a rollback
would be visible to children. Absence of a spawn is not proof of isolation.

`max_sql_op_ns` covers `PDO::prepare`, direct calls (`query` and `exec`),
statement executions and transactions (including recognized direct savepoints).
`sql_lock_or_stall.total_sql_ops` counts these calls, even if they fail. A
prepare followed by one execution counts as two timed calls but only one
`sql_ops` operation. A blocked prepare alone can trigger the signal with zero
executions. Times exclude nested observed calls. A stall takes
at least 250 ms; the signal requires the longest operation to also reach
`--min-ms` and the stalls together to account for at least half the PDO layer.
A slow schema operation may qualify for both signals. Check contention, timeouts
and query plans; no lock is inferred from volume alone.

`profiler_in_test` identifies actual collection during tests, not the value of
an environment variable. `collectors` lists the observed events:
`SymfonyProfiler` (enabled `collect` or `saveProfile`), `DoctrineDebug`
(Symfony bridge `DebugDataHolder::addQuery`), `DoctrineLogger` (DBAL logging
middleware query, exec or statement execution) and `LaravelQueryLog`
(`logQuery` with query logging enabled). Nested PDO work and Laravel query
event dispatch (`QueryEvent`, layer `connection`) are not charged to the
profiler. Wrapper time is exposure, not the cost of the log append alone.
Disable collection in test configuration unless the test relies on it.

### Infrastructure boundaries

Each signal below has a corresponding **exclusive** layer of the same name.
The signal uses **inclusive** time across one case, including setup and
teardown. Within a boundary, nested calls count once for both time and
`calls`: for example, Laravel delegating a command to Predis is one operation.
`first_site` is the first call's non-vendor PHP caller, not necessarily the
slowest site. `nested_sleep_ns` is observed sleep inside those calls, for
example retry back-off inside a synchronous job: when it dominates, look at the
`sleep` and `outbound_http` signals before faking the boundary. The same `--min-ms` cutoff applies even to a single call.
No URLs, hosts, headers, Redis keys, payloads, addresses, cryptographic
inputs, scanned paths or search patterns are recorded.

- **`outbound_http`** (`OutboundHttp`): `curl_exec`, `curl_multi_exec`,
  Guzzle's stream handler and Symfony NativeResponse's open step. Multi-cURL
  calls are **pump iterations, not request counts**. After `curl_multi_exec`,
  `curl_multi_select` time outside those calls also contributes to exposure;
  it stays in `process` (`Poll`) for exclusive accounting (`multi_wait_ns`).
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
  stat calls are not hooked. A framework scanning config on boot can point to
  `setUp`. Check for per-dataset directory walks.

### ORM and factories

**Possible application N+1.** Each outermost Laravel HTTP or Symfony BrowserKit
request in the test action stands alone (including redirects followed inside
that call). If several qualify, the one with the
most PDO time supplies all fields. `body` covers the rest of PHPUnit's `runTest`,
never the request itself. Neither includes observed setup, teardown, factories,
fixtures or database resets. Repetitions across separate requests do not count
together. `first_site` is the first non-vendor caller found when the leading
template crosses the threshold or takes the lead. Check loops on that endpoint or
in the test action and compare eager loading (`with()` or `JOIN FETCH`). Repeated
reads are evidence, not proof: intentional polling can look the same.

**Lazy loading.** This is a separate, case-wide signal, even for one sufficiently
slow load. `events.LazyLoad` measures Eloquent `getRelationshipFromMethod`;
`events.DoctrineLazyLoad` (layer `orm`) measures `PersistentCollection::doInitialize`
and `BasicEntityPersister::loadById` called directly from `ProxyFactory` (ORM
2.20). A second-level cache or a custom persister can bypass the proxy hook.
Already hydrated collections and ordinary `find()` calls are not proxy loads.
`calls` counts observed resolutions, not SQL statements; `exposed_ns` counts
nested intervals only once. The site is the first available non-vendor caller.

**Factory cascades.** A root is depth 1. A factory building another factory
inside it adds one level. A chain of three (`top_level: 1`, `nested: 2`,
`max_depth: 3`) or repeated children can flag a case. Counts cover the whole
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
`FactoryItem` and `Foundry` events retain their own semantics. The profile is
limited to 64 classes per case and 255 bytes per class name; exceeding either
limit clips the case but keeps the aggregate counts and depth. Anonymous and
eval-defined classes share `<anonymous>`.

`sql_ops` counts PDO execute, query and exec (excluding recognized direct savepoint commands). Template calls count prepare, query and exec. Multiple executions of an already prepared statement do not increase its template count. In-memory hashes can collide. SELECT detection ignores leading whitespace but not comments; exact template matching does not normalize whitespace or variable SQL literals. Only native `password_hash` inside actual factory frames counts as factory hashing. PHP evaluates arguments before entering a method.

The observer retains up to 32,768 scans and 4,096 distinct SQL identities per case and tracks handles below 262,144. A growing managed set requires at least 16 positive scans, a last-quarter median at least twice and at least 16 above the first-quarter median, positive slope, R² ≥ 0.80 and at least 70% estimated revisits. A sharp drop or a zero splits the run. Handles can be reused.

## Terminal summary

The CLI prints the valid case count, time inside cases, total runner time and exit; warnings about exclusions, clipping or missing PDO coverage; up to five layers by time; material work outside cases; the three slowest tests; and up to three signals (the top entry of
the most exposed kinds) with `file::method`, the first site when known
(`file:line`), and a next check. Extra kinds are counted, not listed. With no
signal it prints `No signal above N ms.`
