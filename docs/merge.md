# Merge CI shards

Give `dawdle merge` two or more local [`dawdle/1` reports](report.md) for
**different parts of one run**. Use `diff`, not `merge`, for two revisions.
No test runner, compiler, extension or network access is needed in the final
job. Choose the PHP CLI with `PHP_BINARY` if necessary.

```sh
vendor/bin/dawdle merge shard-1.json shard-2.json shard-3.json
vendor/bin/dawdle merge --out suite.json shard-*.json
vendor/bin/dawdle merge --format=json --rebalance=4 shard-*.json
vendor/bin/dawdle diff previous-suite.json suite.json
```

The default `--format human` shows the slowest shard and a proposed split.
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

The aggregate is still `dawdle/1`. `runner_ns` is the maximum input
`runner_ns`, **not** a measurement of pipeline elapsed time. It does not
include queueing, staggered starts or steps outside the runner commands.
Each shard's `outside` block stays in its own report; the aggregate has none.
`pipeline` adds:

- `units`, `sum_runner_ns`, `critical_path_ns` (the maximum), `mean_unit_ns`,
  `median_unit_ns` and `imbalance_ratio` (null if all times are zero).
- `straggler` (input basename) and `straggler_unit` (1-based input position).
  Ties pick the first maximum. `units_summary`, in input order, marks **all**
  ties with `is_critical_path`. Each has `name`, `runner_ns`, `wall_ns`,
  `php`, `min_ms`, `runner_exit`, `incomplete_processes`, `tests`,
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
The aggregate sums case metrics and takes maxima for peaks. As with workers,
case indices include exclusions and are offset in input order. The global top
ten per signal and ten slowest cases come from each input's bounded lists.
The first ten exclusions are retained. No new cross-process signal is inferred.

Check `warnings` before comparing. Different PHP versions produce `php: "mixed"`.
Different thresholds use the largest `min_ms` and discard weaker findings;
missing evidence cannot be recovered. The first nonzero `runner_exit` is
retained. A nonzero exit, a partial shard (`incomplete_processes`), excluded cases
(`invalid_tests`) or clipped counters (`clipped_tests`) are flagged by shard.
The merged report carries `partial` and the summed `incomplete_processes`. `merge` checks the same schema, case
references and balances as `diff` and also requires balanced `layers_ns`
for each file. Use trusted reports and non-sensitive
filenames: a merged artifact still contains project paths and test names.
