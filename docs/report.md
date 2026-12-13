# Dawdle report

When profiling, `--format json` writes a single `dawdle/1` document to stdout. `--out` saves the same document. Treat fields as additive within this schema. Check the runner exit status and whether any cases were excluded before drawing conclusions. The CLI and JSON are the public interface; the native pipe is internal.

To compare two saved reports without the native module, use [`dawdle diff`](diff.md). Its output has a separate schema, `dawdle-diff/1`.

## JSON contract

```json
{
  "schema": "dawdle/1",
  "php": "8.3.6",
  "runner_exit": 0,
  "runner_ns": 38000000,
  "min_ms": 10.0,
  "scope": "TestCase::run in the serial runner process",
  "totals": { "tests": 1, "invalid_tests": 0, "wall_ns": 20000000, "...": "other metrics" },
  "excluded": [],
  "slowest": [{ "file": "tests/FooTest.php", "method": "testFoo", "case_index": 1, "wall_ns": 20000000 }],
  "files": { "tests/FooTest.php": { "...": "metrics of that file" } },
  "signals": { "sleep": [ { "file": "...", "method": "...", "case_index": 1, "exposed_ns": 12000000 } ] }
}
```

- `runner_exit` is the test command's status. `runner_ns` measures the entire command, including bootstrap and teardown, not the module build.
- `min_ms`: inclusive minimum for **all** signals (default 10). Zero includes any positive exposure. `signals` and `files` are objects even when empty.
- `totals.tests` counts valid cases. `totals.invalid_tests` counts excluded cases. Their sum is the number of observed case invocations. `excluded` contains the first ten as `case_index`, `file`, `method` and `reason` (`fiber`, `stack`, `depth`, `aborted` or `process_isolation`). Excluded cases contribute no timing or signal data. With no valid cases, totals contain only the basic counts, wall time and empty layers. A missing footer or malformed stream is an error, not a partial report.
- `slowest` lists up to ten valid cases by `wall_ns` descending. Indices are 1-based in execution order **including exclusions**, so repeated invocations remain distinguishable without exporting dataset values.
- `scope`: `TestCase::run` in one serial runner. For `php artisan test`, this is the PHPUnit or Pest child, not Artisan. `runner_ns` and `runner_exit` still describe the entire Artisan command.
- `files`: keyed by path relative to the working directory (using `../` for external paths), sorted by `wall_ns` descending.
- `totals` and each `files` entry share these valid-case metrics. Sums, except the
  `*peak*` values and `max_depth`, which are maxima:
  - `tests`, `wall_ns`, `setup_ns`, `http_ns`, `clipped_tests`, `pest_tests`, `db_without_pdo_tests` (database-layer activity without observed PDO statements)
  - `layers_ns`: exclusive ns per layer (`managed`, `orm`, `pdo`, `kernel`,
    `hasher`, `sleep`, `process`, `gc`, `factory`, `mockery`, `setup`, `body`, `teardown`, `request`, `other`, ...).
    Layers sum exactly to `wall_ns`.
  - `events`: per event `calls` and `inclusive_ns`. Inclusive times overlap and
    must not be added together.
  - SQL: `sql_ops`, `sql_template_calls`, `sql_distinct_per_case_sum`,
    `sql_repeats`, `peak_template_count`. Only counts and timings; no SQL text.
  - Managed set: `scans`, `visits`, `revisited`, `flushes`, `growth_ns`,
    `growth_cases`.
  - Other counters: `sleeps`, `gc_calls`, `kernel_inits`,
    `fixtures_inclusive_ns`.
  - Factories: `factory_sql_ops`, `factory_peak_template_count`,
    `factory_peak_select_count`, `factory_pdo_ns`, `factory_hash_ns`.
    When logical factory builds were observed, `factory_profile` contains
    `calls`, `top_level`, `nested`, `max_depth`, `inclusive_ns` (all roots)
    and `cascade_ns` (roots with at least one nested build).

### Signals

Signal kinds and layers are additive within `dawdle/1`. Older reports may
lack them. A missing signal does not imply that the operation never occurred.

Each kind maps to a list of at most 10 entries, ordered by `exposed_ns`
descending (ties keep trace order). Entries have `file`, `method`, `case_index`
(1-based, in trace order) and `exposed_ns`, plus kind-specific fields:

| Kind | Exposed time | Extra fields |
| --- | --- | --- |
| `growing_managed_set` | scan time of a steadily growing set | `scans`, `visits` |
| `sleep` | sleep layer | `first_site` |
| `wait_or_spawn` | process layer | |
| `repeated_sql` | all PDO time, when one exact template occurs 10+ times | `peak_template_count` |
| `request_repeated_reads`, `body_repeated_reads` | all PDO time in the matching scope, when one SELECT template occurs 5+ times | `scope` (`request` or `body`), `peak_select_count`, `sql_ops`, `first_site` (if known) |
| `lazy_loading` | inclusive time resolving Eloquent relations and initializing Doctrine collections or proxies | `calls`, `first_site` (if known) |
| `gc`, `kernel`, `eloquent`, `mockery`, `prophecy`, `faker`, `cake_orm` | the layer | |
| `hashing` | hasher layer | `first_nonfactory_hash_site` (if known) |
| `outbound_http` | observed transport, including multi-cURL waits | `calls`, `first_site` (if known) |
| `redis` | inclusive client operations | `calls`, `flush_or_keys_ops`, `first_site` (if known) |
| `crypto_kdf`, `mailer`, `blade`, `bus`, `filesystem_scan` | inclusive boundary time | `calls`, `first_site` (if known) |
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
  reads, lazy-loading and cascade signals are excluded and the terminal prints a warning.
- Subprocesses started by tests are not profiled; only selected waits and spawn calls appear as `process` time, not child execution traces.
- Signal storage is bounded: only the best 10 entries per kind are kept; metrics are
  aggregated per file while reading, in a single pass.
- Paths are reported relative to the working directory. Reports contain no SQL
  text, SQL hashes, parameters, credentials or dataset values.

### Infrastructure boundaries

Each signal below has a corresponding **exclusive** layer of the same name.
The signal uses **inclusive** time across one case, including setup and
teardown. Within a boundary, nested calls count once for both time and
`calls`: for example, Laravel delegating a command to Predis is one operation.
`first_site` is the first call's non-vendor PHP caller, not necessarily the
slowest site. The same `--min-ms` cutoff applies even to a single call.
No URLs, hosts, headers, Redis keys, payloads, addresses, cryptographic
inputs, scanned paths or search patterns are recorded.

- **`outbound_http`** (`OutboundHttp`): `curl_exec`, `curl_multi_exec`,
  Guzzle's stream handler and Symfony NativeResponse's open step. Multi-cURL
  calls are **pump iterations, not request counts**. After `curl_multi_exec`,
  `curl_multi_select` time outside those calls also contributes to exposure;
  it stays in `process` (`Poll`) for exclusive accounting. This isn't full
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

### Database and factories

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

The CLI prints the valid case count, time inside cases, total runner time and exit; warnings about exclusions, clipping or missing PDO coverage; up to five layers by time; the three slowest tests; and up to three signals (the top entry of
the most exposed kinds) with `file::method`, the first site when known
(`file:line`), and a next check. Extra kinds are counted, not listed. With no
signal it prints `No signal above N ms.`
