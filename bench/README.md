# What does Dawdle cost?

A profiler changes timing. This is a local comparison of the same suites run with plain PHP and under Dawdle 0.3.1 (unreleased) and its `dawdle/2` report, not a performance guarantee.

- [results.csv](results.csv): all 108 timed invocations (54 plain, 54 Dawdle) of the measured build.
- [parity.json](parity.json): the invariant counters expected for each workload (case counts, SQL operations, clipped cases, event call counts, JUnit manifest and per-file digests).
- `php bench/verify.php` recomputes the table below from those two files and checks case counts, SQL operation counts, absence of clipped cases, assertion stability and balanced conditions. It needs only PHP; no project data, raw traces or SQL.
- `bench/compare.php` produces new samples for your own suite (see [Reproduce](#reproduce)).

## Results

Wall-clock means, seconds. A = plain PHP, C = Dawdle (`dawdle/2`). Overhead = `100 × (mean(C) / mean(A) − 1)`; **not** a percentage of the profiled time. Measurements include process startup, runner, identical JUnit logging and, for C, the CLI, collection, analysis and JSON file. The native module was built before measurement. Each row is a separate workload, some overlap. Do not add rows together.

| Workload | Cases / assertions | Runs per condition | A | C | C overhead |
| --- | ---: | ---: | ---: | ---: | ---: |
| Laravel.io integration + HTTP | 77 / 154 | 6 | 20.0854 | 21.4807 | **+6.95%** |
| Spatie Activitylog | 149 / 390 | 12 | 1.6024 | 1.8392 | **+14.77%** |
| Activitylog, filter | 9 / 15 | 18 | 0.2785 | 0.3318 | **+19.14%** |
| Laravel.io, BlockUsers only | 6 / 10 | 6 | 2.0404 | 2.1956 | **+7.60%** |
| Short SQLite cases (synthetic) | 1,500 / 4,500 | 12 | 0.1142 | 0.2243 | **+96.38%** |

This was a shared host with few repetitions: small differences can be noise (three profiled runs of the full Activitylog suite under Dawdle 0.2.0 ranged from 1.99 to 2.33 s). The synthetic workload is deliberately hostile to per-case overhead: the fixed cost per case dominates when each case takes under a millisecond. There, about half of the 0.11 s difference is the analysis after the runner exits: about 0.05 s for 1,500 cases, down from 0.07 s in 0.3.0 (reading the same trace, in separate runs outside the CSV). It grows with the number of cases, not with their duration; the rest is the observer during the run and Dawdle's own startup. The CSV also holds CPU time (`cpu_s`: child user + system) and summed JUnit case time (`junit_s`) for every run.

## Method

- Measured on 2026-12-14. Linux x86-64, PHP 8.2.26 NTS, Xdebug off, SQLite, no test network, Docker with 1.6 CPUs and 1,800 MiB limit. One invocation at a time, fresh CLI process, clean tracked sources. Times use `hrtime(true)` around the command inside the container, not the Docker client. No compilation or installation in the timed interval. Plain and profiled invocations were interleaved. The `run` column preserves the original sequence numbers, including gaps. No outlier removal. `cpu_s` is child user + system CPU; `junit_s` sums case durations, not nested suites.
- [Laravel.io](https://github.com/laravelio/laravel.io/tree/d523b64e153fb3cb08760c6b4cd16ff006f45e0b): Laravel 10.39.0, Pest 2.30.0, PHPUnit 10.5.5, original lock. `vendor/bin/pest tests/Feature/BlockUsersTest.php tests/Integration/Jobs tests/Integration/Models tests/Integration/Rules tests/Integration/Queries`. The smaller slice runs just the first file. Local empty `.env`. The selected paths did not require Horizon or image metadata; `ext-pcntl` and `ext-exif` requirements were ignored for this historical fixture only.
- [Activitylog 4.10.2](https://github.com/spatie/laravel-activitylog/tree/bb879775d487438ed9a99e64f09086b608990c10): Laravel 12.44.0, Testbench 10.10.0, Pest 3.8.7, PHPUnit 11.5.56. `vendor/bin/pest`, or add `--filter='it can log an activity'`. Historical dependency set for offline testing, not recommended production versions; its Laravel release has published security advisories, so Composer's advisory blocking must be off to install it. The current supported integration fixtures have their own locks.
- `bench/ShortTest.php` uses PHPUnit 9.6.39 with 1,500 data-provider cases, three prepares and executions per case on one in-memory SQLite connection. It is an instrument benchmark, not a third application.

## Reproduce

From a **disposable test project** with a stable, passing suite, a disposable database, no separate JUnit option, no workers and no skipped cases:

```sh
/path/to/dawdle/bin/dawdle --build
php /path/to/dawdle/bench/compare.php vendor/bin/phpunit tests/ExampleTest.php > samples.jsonl
```

This runs the selected suite **4 times** by default (plain, Dawdle, Dawdle, plain). `DAWDLE_CYCLES=n` repeats that block n times. Each output line is one JSON sample with `condition` (`A` plain, `C` Dawdle), `wall_s`, `cpu_s`, `junit_s`, `tests`, `assertions` and, for `C`, the profiler's per-file digest, event call counts and integral counters. The harness aborts on runner failure, clipping, unbalanced exclusive time, absent results, or differences in the ordered class/name/assertion inventory between runs.

To rebuild the shipped workloads, `bench/ShortTest.php` needs PHPUnit 9.6.39 and `vendor/bin/phpunit bench/ShortTest.php`; the application workloads are described under Method.

## Accuracy

All 54 Dawdle invocations observed the same number of cases as the JUnit log (`verify.php` checks this per row), and the retained counters record zero clipped cases. The SQL operation count was identical across runs of a workload: 75,836 PDO operations (338 under factories) in Laravel.io and 2,756 in Activitylog. Random data changes the number of Faker calls in Laravel.io between runs (3,576–3,657 here); the CSV keeps each count. This shows stable counters on known workloads, not that arbitrary application behavior, timings or unobserved child processes are identical.

Dawdle avoids registering an observer outside a profiled run, dispatches candidates through a table indexed by the first letter of the class, resets SQL slots by generation, batches decimal trace records into a bounded buffer and writes each case to a private per-process trace when it ends. The controller reads the traces after the runner exits, without a separate report process. Zend dispatch still has a cost even for a negative match. Measure proposed speedups repeatedly **without** the profiler.
