# Merge CI shards

Give `dawdle merge` two or more local [`dawdle/2` reports](report.md#two-levels) for
**different parts of one run**. Use `diff`, not `merge`, for two revisions.
No test runner, compiler, extension or network access is needed in the final
job. Choose the PHP CLI with `PHP_BINARY` if necessary.

```sh
vendor/bin/dawdle merge shard-1.json shard-2.json shard-3.json
vendor/bin/dawdle merge --out suite.json shard-*.json
vendor/bin/dawdle merge --format=json --rebalance=4 shard-*.json
vendor/bin/dawdle diff previous-suite.json suite.json
```

The default `--format human` shows the slowest shard, a proposed split and where to start in the whole suite.
`--format json` writes just the aggregate to stdout. Either form accepts
`--out PATH` for a **new** local JSON file. Use `--` before names starting
with `-`. A successful merge exits 0, even for reports of failed tests.
Bad options, unreadable reports, invalid data and existing output paths exit 2.

## Which job sets the pace?

For shards taking 20, 7 and 3 seconds, the sum is 30 runner-seconds, but the
last shard ends after **20 seconds** if they start together. The mean is 10,
the median 7 and the imbalance **2.00×** (max / mean). Speeding up the
three-second shard alone won't shorten that wait. Start with the slowest
shard's own report.

The aggregate is a `dawdle/2` report; shards from `dawdle/1` are rejected. `runner_ns` is the maximum input
`runner_ns`, **not** a measurement of pipeline elapsed time. It does not
include queueing, staggered starts or steps outside the runner commands.
`pipeline` adds:

- `units`, `sum_runner_ns`, `critical_path_ns` (the maximum), `mean_unit_ns`,
  `median_unit_ns` and `imbalance_ratio` (null if all times are zero).
- `straggler` (input basename) and `straggler_unit` (1-based input position).
  Ties pick the first maximum. `units_summary`, in input order, marks **all**
  ties with `is_critical_path`. Each has `name`, `runner_ns`, `wall_ns`,
  `dawdle_version` (`unknown` for reports up to 0.9.0), `php`, `min_ms`, `runner_exit`, `incomplete_processes`, `tests`,
  `invalid_tests` and `clipped_tests`.
- `lpt.buckets`, each with `files` and estimated `wall_ns`, and
  `lpt.estimated_max_ns`, the largest proposed load. By default the number
  of buckets is the number of inputs. Use `--rebalance K` (1–1024) to try
  another split. No files are moved and no CI configuration is written.

## How to read the estimate

Longest processing time first (LPT) places the heaviest remaining file in the
lightest bucket, breaking load ties by bucket order. For files taking 8, 7,
6 and 5 seconds, two buckets get 8 + 5 and 7 + 6, for an estimated bottleneck
of 13 seconds. **These are summed case times, not runner times or guaranteed
savings.** LPT assumes serial work within each bucket, comparable machines and
interchangeable files. It cannot model boot costs, contention or parallelism
inside a shard. Check PHPUnit suites, fixtures, service and database isolation
before moving a file. Then measure again without the profiler.

## Comparability and warnings

Use the same working directory layout and disjoint selections. Identical
relative paths are combined into one file; repeated inputs count repeatedly.
The aggregate sums case metrics and takes maxima for peaks, such as a `password_hashing` finding's `max_cost` (shards before 0.7.0 have none). Framework password hashing that a shard before 0.7.0 located at each call site merges into the finding of its `scope`, and its examples take that site. [CPU time](report.md#cpu-time) adds up like case time; if a shard with tests did not measure it (reports up to 0.9.0), it is left out of the totals and files, with a warning, since a partial sum would pass for the whole one. **When you upgrade from 0.9.0 or earlier, start with the job that runs `merge`**: an older `merge` adds up the CPU of the shards that have it, without a warning, and `diff` cannot tell. The `outside` blocks of the shards are summed too, as for workers (it can exceed `runner_ns`): phases, layers, events, `sql_ops` and `spawns` add up, `max_wait_ns` is the maximum, and `max_wait_site` and `max_wait_packages` come from the shard with that slowest wait. A shard without `outside` adds nothing to it. `frameworks` is recomputed from the merged events. `database_drivers` is the sorted union of the shards' drivers; a shard from before 0.6.0 has none and adds none, and the summary names them. As with workers,
case indices include exclusions and are offset in input order. The ten slowest cases come from each input's bounded lists.
The first ten exclusions are retained. `totals.excluded_by_reason` adds up across shards, and is left out when a shard from before 0.6.0 excluded cases without counting them by reason, since a partial count would pass for the whole one. Advice that depends on how many cases each test process ran (the `autoload` hotspot) counts a shard's `workers`, or one process for a serial shard.

Check `warnings` before comparing. Different PHP versions produce `php: "mixed"`.
Different thresholds use the largest `min_ms` and discard weaker findings;
missing evidence cannot be recovered. The first nonzero `runner_exit` is
retained. A nonzero exit, a partial shard (`incomplete_processes`), excluded cases
(`invalid_tests`) or clipped counters (`clipped_tests`) are flagged by shard.
The merged report carries `partial` and the summed `incomplete_processes`. `merge` checks the same schema, case
references and balances as `diff` and also requires balanced `layers_ns`
for each file and for each `outside` block, whose phases must also sum to its `wall_ns`. Use trusted reports and non-sensitive
filenames: a merged artifact still contains project paths and test names.

## Findings in a merged report

Findings are re-aggregated, not concatenated. Findings with the same kind and
location in several shards become one: `exposed_ns` and `cases` are summed, the
three heaviest examples are kept with their case indices offset like the other
indices, and the counters that sum (`calls`, `retry_sleep_ns` and similar) are
added, with peaks taken as maxima. `advice` is written again for the merged
report.

- **`files` is summed across shards.** A shard report does not list the files of a
  finding, so a file split across shards counts once per shard. Read it as an upper bound
  when files are shared between inputs.
- **Layer hotspots are recomputed** from the merged totals and files, not
  added: a layer can become (or stop being) a hotspot once all shards are combined.
- **Shard text is sanitized in the terminal.** Reports can come from other checkouts, so control
  characters in sites, packages, methods or advice print as `?`; the saved JSON keeps them as read.
- **The highest `min_ms` applies** to the merged totals. Each shard already dropped the findings
  below its own `min_ms`, so a cause that was just below the threshold in every
  shard is missing even if its sum would pass. Use the same `--min-ms` (or zero) on every shard
  when you merge.
- The terminal summary prints the shard warnings and the warnings of a single run, then the split between
  shards, and ends with the same blocks as a [single run](report.md#terminal-summary), from `START HERE` on. A
  `repeated_reads` with ten or more repeats of one SELECT keeps its always-reported rule.
