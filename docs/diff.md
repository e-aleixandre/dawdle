# Compare two reports

Run `vendor/bin/dawdle diff [options] base.json head.json` with two local
[`dawdle/1` reports](report.md). Base is the reference; head is the new run.
The comparison runs in PHP, without a test runner, compiler, native module or
network access. Use `PHP_BINARY` to select the CLI. Use `--` before file names
that start with `-`.

```sh
vendor/bin/dawdle diff base.json head.json
vendor/bin/dawdle diff --out changes.json base.json head.json
vendor/bin/dawdle diff --format=json --fail-on-regression \
    --max-wall-pct 20 --min-wall-delta-ms 250 base.json head.json
```

The default summary shows totals, the five largest exclusive layer changes,
up to three increases and three decreases by file for each of case time and SQL
count, and up to five signal changes. Rank is by absolute change, not percent.
`--format=json` prints only JSON. `--out PATH` additionally saves the same JSON
in a **new local file**, even when a regression makes the command exit 1.

The reader checks the schema, metadata and case references. It also checks
that exclusive layers sum to case time and per-file test counts, case time
and SQL counts agree with the totals. Extra fields are ignored.

## Check comparability first

Use the same filter, working directory, PHP version, database state, coverage
settings and signal threshold. Check `warnings` before attributing a change to
an optimization. Dawdle warns about nonzero runner exits (even if equal),
different valid case counts overall or by file, partial reports (a side with `incomplete_processes`), exclusions, clipped counters,
and differences in PHP version, `min_ms`, report scope or observed process count. Matching counts do **not** prove
the same cases ran. A removed file may just be a rename or a changed filter.

Only valid cases contribute to totals. In an entirely excluded run, omitted
activity counters count as zero, **not** evidence of improvement. Warnings do
not suppress deltas or change the exit code: check the original runner status
and reject unsuitable comparisons separately in CI. Confirm time savings with
repeated runs of the same suite **without profiling**.

## CI thresholds

A regression is a **positive increase** in either total below that is both
**above** the percentage limit and **at least** the absolute minimum:

| Total | Percentage limit | Absolute minimum |
| --- | --- | --- |
| `wall_ns` (inside cases) | `--max-wall-pct 15` | `--min-wall-delta-ms 100` |
| `sql_ops` (observed PDO operations) | `--max-sql-pct 10` | `--min-sql-delta 20` |

Options accept finite non-negative numbers. When the base is zero, only the
absolute minimum applies. For example, 100 → 160 ms is below the default
minimum despite a 60% increase. 500 → 600 ms meets both conditions.
Runner startup, individual files, layers and signals are diagnostic only.
These thresholds filter small changes; they are not a statistical test.

- **0:** valid comparison, unless the opt-in gate below fired.
- **1:** `--fail-on-regression` and at least one threshold pair triggered.
- **2:** usage, input, JSON, incompatible report or output error.

## JSON contract: `dawdle-diff/1`

Every metric has the same shape. For example, `totals.wall_ns` for the
500 → 600 ms comparison is:

```json
{"base":500000000,"head":600000000,"delta":100000000,"pct":20}
```

`delta` is head minus base in the original units. `pct` is `100 * delta / base`,
`null` for a zero base (including zero to zero). The terminal rounds for display;
thresholds use unrounded values. Missing sides of layers, files and signals use
zero for the calculation.

- `schema`: `dawdle-diff/1`. Treat fields as additive.
- `base`, `head`: objects with `php`, `runner_exit`, `min_ms`, `tests`,
  `incomplete_processes`, `invalid_tests` and `clipped_tests` from each run.
- `warnings`: list of strings. `thresholds`: effective `max_wall_pct`,
  `min_wall_delta_ms`, `max_sql_pct`, `min_sql_delta`. `regressions`: list of
  triggered metric names, populated even without `--fail-on-regression`.
- `totals`: metrics for `wall_ns`, `runner_ns` (whole command, or longest shard for a [merged report](merge.md)), `sql_ops`,
  `factory_sql_ops`, `sleeps`, `gc_calls` and `kernel_inits`, plus
  `outside_ns` (`outside.wall_ns`) when both reports have an `outside` block.
- `layers_ns`: object keyed by exclusive layer name, including unchanged layers.
- `files`: object keyed by exact report path. Each value has `status` (`added`,
  `removed` or `matched`), plus `wall_ns` and `sql_ops` metrics. Neither paths
  nor signal sites are opened by the comparison.
- `signals`: list of changes by descending absolute exposure delta. Each has
  `kind`, `file`, `method`, `status` and an `exposed_ns` metric.

Signals match by kind, file and method, using the **largest reported exposure**
for repeated invocations. Execution indices can shift; dataset values aren't
available to pair invocations. `new` and `resolved` mean present only in head or
base respectively, **not** proof that a problem appeared or disappeared. Each
report retains at most ten entries per kind meeting its signal threshold. For a
match, `increased` or `decreased` requires a change of at least **10 ms and
20%** of the base exposure. Signals can overlap; never add them up as savings.

The same rules apply to `request_repeated_reads`, `body_repeated_reads`,
`lazy_loading` and `factory_cascade`. A `new` signal may reflect a newer
profiler rather than a code change. Check the [original reports](report.md#signals)
for call sites, query counts, nesting depth and per-class factory timings;
these fields are not compared. Use the same profiler revision on both sides.
