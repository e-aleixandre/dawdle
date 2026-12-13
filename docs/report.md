# Dawdle report

`--format json` writes a single `dawdle/1` document to stdout. `--out` saves the same document. Treat fields as additive within this schema. Check the runner exit status and whether any cases were excluded before drawing conclusions. The CLI and JSON are the public interface; the native pipe is internal.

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
  `*peak*` values, which are maxima:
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

### Signals

Each kind maps to a list of at most 10 entries, ordered by `exposed_ns`
descending (ties keep trace order). Entries have `file`, `method`, `case_index`
(1-based, in trace order) and `exposed_ns`, plus kind-specific fields:

| Kind | Exposed time | Extra fields |
| --- | --- | --- |
| `growing_managed_set` | scan time of a steadily growing set | `scans`, `visits` |
| `sleep` | sleep layer | `first_site` |
| `wait_or_spawn` | process layer | |
| `repeated_sql` | all PDO time, when one exact template occurs 10+ times | `peak_template_count` |
| `gc`, `kernel`, `eloquent`, `mockery`, `prophecy`, `faker`, `cake_orm` | the layer | |
| `hashing` | hasher layer | `first_nonfactory_hash_site` (if known) |
| `fixtures` | largest inclusive fixture event | |
| `laravel_boot`, `database_reset` | largest inclusive event | `database_reset`: `events` |
| `factory`, `cake_fixtures` | inclusive event time | |
| `factory_hash` | factory hashing | `first_site` (if known) |
| `factory_repeated_reads` | all factory PDO time, when 5+ selects of a template | `peak_select_count`, `factory_sql_ops` |

## Semantics and limits

- Exposed time is the time at stake, not a saving. Signals overlap; do not sum
  them.
- `growing_managed_set` is a witness (16+ scans, at least doubling, mostly
  revisits, linear fit), not proof of complexity. `factory_repeated_reads`
  covers all factory PDO time and does not prove N+1.
- A clipped case (`clipped_tests > 0`) hit a counter limit: its growth and
  factory read signals are excluded and the terminal prints a warning.
- Subprocesses started by tests are not profiled; only selected waits and spawn calls appear as `process` time, not child execution traces.
- Signal storage is bounded: only the best 10 entries per kind are kept; metrics are
  aggregated per file while reading, in a single pass.
- Paths are reported relative to the working directory. Reports contain no SQL
  text, credentials or dataset values.

`sql_ops` counts PDO execute, query and exec (excluding recognized direct savepoint commands). Template calls count prepare, query and exec. Multiple executions of an already prepared statement do not increase its template count. In-memory hashes can collide. Factory SELECT matching ignores leading whitespace but not comments or variable SQL literals. Only native `password_hash` inside actual factory frames counts as factory hashing. PHP evaluates arguments before entering a method.

The observer retains up to 32,768 scans and 4,096 distinct SQL identities per case and tracks handles below 262,144. A growing managed set requires at least 16 positive scans, a last-quarter median at least twice and at least 16 above the first-quarter median, positive slope, R² ≥ 0.80 and at least 70% estimated revisits. A sharp drop or a zero splits the run. Handles can be reused.

## Terminal summary

The CLI prints the valid case count, time inside cases, total runner time and exit; warnings about exclusions, clipping or missing PDO coverage; up to five layers by time; the three slowest tests; and up to three signals (the top entry of
the most exposed kinds) with `file::method`, the first site when known
(`file:line`), and a next check. Extra kinds are counted, not listed. With no
signal it prints `No signal above N ms.`
