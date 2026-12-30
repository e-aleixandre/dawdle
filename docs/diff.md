# Compare two reports

Run `vendor/bin/dawdle diff [options] base.json head.json` with two local
[`dawdle/2` reports](report.md#two-levels). Base is the reference; head is the new run.
The comparison reads `dawdle/2` only; save new reports with the current Dawdle. It runs in PHP, without a test runner, compiler, native module or
network access. Use `PHP_BINARY` to select the CLI. Use `--` before file names
that start with `-`.

Save a report on each revision with the same PHP version, working directory, test selection and `--min-ms` threshold. Use a fresh path for each run:

```sh
vendor/bin/dawdle --out base.json vendor/bin/phpunit tests/Feature
# Apply the change, then run the same tests.
vendor/bin/dawdle --out head.json vendor/bin/phpunit tests/Feature
vendor/bin/dawdle diff base.json head.json
vendor/bin/dawdle diff --format=json --fail-on-regression base.json head.json
```

If you already have both reports:

```sh
vendor/bin/dawdle diff base.json head.json
vendor/bin/dawdle diff --out changes.json base.json head.json
vendor/bin/dawdle diff --format=json --fail-on-regression \
    --max-wall-pct 20 --min-wall-delta-ms 250 base.json head.json
```

The default summary shows totals, case time and CPU included, the five largest exclusive layer changes,
up to three increases and three decreases by file for each of case time and SQL
count, and up to five finding changes. Rank is by absolute change, not percent.
`--format=json` prints only JSON. `--out PATH` additionally saves the same JSON
in a **new local file**, even when a regression makes the command exit 1.

The reader checks the schema, metadata and case references. It also checks
that exclusive layers sum to case time and per-file test counts, case time
and SQL counts agree with the totals. Extra fields are ignored.

## Check comparability first

Use the same filter, working directory, PHP version, database state, coverage
settings and `--min-ms` threshold. Check `warnings` before attributing a change to
an optimization. Dawdle warns about nonzero runner exits (even if equal),
different valid case counts overall or by file, partial reports (a side with `incomplete_processes`), exclusions, clipped counters,
and differences in Dawdle version (also when only one report says which, or one merges several), PHP version, `min_ms`, report scope, observed process count or database drivers (when both reports name them, since 0.6.0). Matching counts do **not** prove
the same cases ran. A removed file may just be a rename or a changed filter.

Only valid cases contribute to totals. In an entirely excluded run, omitted
activity counters count as zero, **not** evidence of improvement. Warnings do
not suppress deltas or change the exit code: check the original runner status
and reject unsuitable comparisons separately in CI. Confirm time savings with
repeated runs of the same suite **without profiling**.

## Slower, or on a busier machine?

Case time also grows when other programs keep the machine busy. With [CPU time](report.md#cpu-time) in both reports,
the comparison shows both, and adds a note when they change in different ways. Here a change halved the sorting
that a small suite does, and the second run had to share its processor with two other programs:

```text
Dawdle diff | base -> head | 80 -> 80 cases
  Cases         12741.820 ms ->  17520.156 ms  +4778.336 ms (+37.5%)
  PHP CPU        6243.081 ms ->   3115.266 ms  -3127.815 ms (-50.1%)
...
Tests took 37.5% more time and used 50.1% less CPU (PHP + children). Besides the code, machine load, external waits and changes in parallelism can move time and CPU apart, so time alone does not prove that the code is slower or faster. Look at the layers and counts, and repeat both runs with the same tests and machine load.
Regression thresholds exceeded: wall_ns (they do not look at CPU)
```

The note gives the two changes as measured, with PHP and its child processes added up, as in the CPU beside each file. It
appears when time or CPU changed by at least 15% and 100 ms, and the two changes differ by more than half of the larger one.

**It does not say why.** Dawdle cannot tell a busier machine from a slower query, a lock or a new sleep, and the CPU of a
database server is not visible. Nor is time minus CPU the time spent waiting: threads and child processes can compute
while the test waits. CPU is not a count of work either: the same code used up to 20% more in one run
than in another on a busy server. So look at the layers and counts of the comparison (did `sleep`, SQL or garbage
collection change?), and repeat both runs with the same tests on an equally busy machine.

When only one report has CPU time, a warning says so and it is not compared.

## CI thresholds

A regression is a **positive increase** in either total below that is both
**above** the percentage limit and **at least** the absolute minimum:

| Total | Percentage limit | Absolute minimum |
| --- | --- | --- |
| `wall_ns` (inside cases) | `--max-wall-pct 15` | `--min-wall-delta-ms 100` |
| `sql_ops` (observed PDO and `mysqli` operations) | `--max-sql-pct 10` | `--min-sql-delta 20` |

Options accept finite non-negative numbers. When the base is zero, only the
absolute minimum applies. For example, 100 → 160 ms is below the default
minimum despite a 60% increase. 500 → 600 ms meets both conditions.
Runner startup, individual files, layers and findings are diagnostic only.
These thresholds filter small changes; they are not a statistical test. They do not look at
CPU time either: on a busier machine `wall_ns` can go over its limit when the code did not change.

- **0:** valid comparison, unless the opt-in gate below fired.
- **1:** `--fail-on-regression` and at least one threshold pair triggered.
- **2:** usage, input, JSON, incompatible report or output error.

## JSON contract: `dawdle-diff/2`

Every metric has the same shape. For example, `totals.wall_ns` for the
500 → 600 ms comparison is:

```json
{"base":500000000,"head":600000000,"delta":100000000,"pct":20}
```

`delta` is head minus base in the original units. `pct` is `100 * delta / base`,
`null` for a zero base (including zero to zero). The terminal rounds for display;
thresholds use unrounded values. Missing sides of layers, files and findings use
zero for the calculation.

- `schema`: `dawdle-diff/2`. Treat fields as additive.
- `base`, `head`: objects with `dawdle_version` (`unknown` for reports up to 0.9.0), `php`, `runner_exit`, `min_ms`, `tests`,
  `incomplete_processes`, `invalid_tests` and `clipped_tests` from each run.
- `warnings`: list of strings. `thresholds`: effective `max_wall_pct`,
  `min_wall_delta_ms`, `max_sql_pct`, `min_sql_delta`. `regressions`: list of
  triggered metric names, populated even without `--fail-on-regression`.
- `cpu_note`: string, only when [case time and CPU change in different ways](#slower-or-on-a-busier-machine).
- `totals`: metrics for `wall_ns`, `cpu_ns` and `child_cpu_ns` (when both reports measured CPU), `runner_ns` (whole command, or longest shard for a [merged report](merge.md)), `sql_ops`,
  `factory_sql_ops`, `sleeps`, `gc_calls` and `kernel_inits`, plus
  `outside_ns` (`outside.wall_ns`) when both reports have an `outside` block.
- `layers_ns`: object keyed by exclusive layer name, including unchanged layers.
- `files`: object keyed by exact report path. Each value has `status` (`added`,
  `removed` or `matched`), plus `wall_ns` and `sql_ops` metrics, and `cpu_ns` and `child_cpu_ns` when `totals` has them. Neither paths
  nor finding sites are opened by the comparison.
- `findings`: list of changes by descending absolute exposure delta, with `probably_moved` ones last and `unclear` ones placed by `least_change_ns`. Each has
  the finding's `kind` and location fields (`layer`, `pattern`, `scope`, `site`,
  `packages`, `file`, `factory`, `collectors`, when present), `sites` (when its lines moved), `status`, an
  `exposed_ns` metric and, when the number is exact, a `cases` metric (see below).

Layer hotspots (findings with `top_files`) are not compared: a layer crossing the
hotspot share is not a change of its own, and its time is already in the
`layers_ns` changes.

Findings are suite totals, so they match by **kind and location**, not by test:
the same `sleep` at the same `site` in both reports is one change,
whichever cases contributed. Password hashing through a framework's hasher
matches by `scope` alone; in a report from before 0.7.0 it was located at each
call site, and those findings add up to one for the comparison; sites
that were below that report's `min_ms` are missing from its sum. A different file, package or scope is a different
finding.

**Moved lines.** Editing a file moves its lines, so findings that differ only in the line of their `site` are
compared together. If every line of one report is also in the other, each compares with itself, and a line that is
only in one is `new` or `resolved`. Otherwise nothing says which line became which, and Dawdle does not guess: they are
**one** change with `sites`, the exposure of each site in `base` and `head`.

- **One site on each side:** probably the same code. `site` is the one in head and the terminal adds
  `(probably was line N)`. A fixed site and a new one of similar cost look like this too.
- **More sites:** `site` is left out and the terminal says `unclear which is which`. If something changed however they
  pair, `status` is `unclear` and `least_change_ns` is the least that must have changed, which also decides its place
  in the list. It can be more than the delta, when some sites got slower and others faster.
- **`probably_moved`:** the sites can pair without any change large enough to count. These entries come last. It is
  not proof: look at `sites` if the code did not move.

One case that lines alone cannot reveal: if a site was removed and another moved exactly onto its line, the comparison
takes the line that both reports have as the same site.

`new` and `resolved` mean present only in head or base respectively. Because
reports keep **every** finding at or above their own `min_ms`, with no top-10
cut, a finding missing on one side was either below that report's `min_ms` or not
observed. It is **not** proof that a problem appeared or disappeared; compare with the same
`--min-ms`, as the warning says. (`repeated_reads` with ten or more repeats of one SELECT is
reported at any exposure.) For a match, `increased` or `decreased` requires a
change of at least **10 ms and 20%** of the base exposure; smaller changes are
left out, or `probably_moved`. `cases` shows how many cases contributed on each side: a finding can
grow because more cases hit it, not because each got slower. It is left out when several findings of one
report are compared together, because one case can be in more than one of them. Findings can overlap;
never add them up as savings.

Produce both reports with the same Dawdle version: a newer version can add kinds that
appear as `new`, or move time to another layer. The warning tells you when they differ. Check the [original reports](report.md#findings) for
examples, advice, query counts, nesting depth and per-class factory timings; these
fields are not compared.
