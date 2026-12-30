<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/dawdle-siesta-logo-dark.svg">
    <img src="docs/assets/dawdle-siesta-logo-light.svg" width="380" alt="Dawdle">
  </picture>
</p>

# Find what's dawdling in your PHP test suite

Dawdle shows where your **PHPUnit or Pest** suite spends its time, which file to open and what to try. It runs on your machine, and Dawdle itself sends nothing anywhere.

**A real result:** in Kanboard, Dawdle traced a password hash repeated in 1,544 tests to one line of a database migration. [The merged fix](https://github.com/kanboard/kanboard/pull/6084) took the controller tests from **52.38 s to 5.20 s** (median of three runs without the profiler, same 214 tests).

## First run

```sh
composer require --dev dawdle/dawdle
vendor/bin/dawdle vendor/bin/phpunit
```

With Pest, use `vendor/bin/dawdle vendor/bin/pest`. With Laravel, `vendor/bin/dawdle php artisan test`. Add your usual filters at the end.

**You need** PHP 8.2–8.6 (64-bit CLI) on Linux or an Apple Silicon Mac, plus a C compiler and `php-config` for that PHP: the first run compiles a small extension. If you use Docker, run both commands inside the container; with Sail, use [these commands](docs/install.md#laravel-sail). [Install the tools for your system](docs/install.md).

## What you get

This is Kanboard's suite before the fix, shortened:

```text
Dawdle: 1,582 tests, 434.5 s in tests, 435.1 s in total, runner exit 0

START HERE
  Password hashing: 325.1 s, 74.8% of test time
  1,544 tests in 306 files

  Open     app/Schema/Sqlite.php:1569
  Seen in  tests/units/Model/UserModelTest.php::testGetByExternalId
  Try      Observed bcrypt cost 12 in tests (cost 4 is ~256x faster). Use the
           lowest hashing cost in the test environment, for example
           password_hash() with cost 4. Never lower production settings.

THEN
   8.4%  Tables created, changed or emptied around tests (36.7 s)
         app/Schema/Sqlite.php:344
   2.7%  Similar setup repeated in 46 tests (11.7 s)
         tests/units/Core/Http/RequestTest.php
...
```

Open the file, confirm the cause, then make one change and time the suite again without Dawdle. The times show where to look, not how much you will save. Here the merged fix kept the hashing cost and reused the migrated database instead.

Beside the time of the suite and its slowest tests, Dawdle shows the CPU that PHP used, which helps to tell a test that computes from one that waits. When you compare two runs, it says when [time and CPU change in different ways](docs/diff.md#slower-or-on-a-busier-machine), as on a busier machine. It cannot see the CPU of your database server.

When time stands out but Dawdle finds no specific cause, it says so, points to the heaviest file and lists the known causes next. When nothing reaches the threshold (10 ms by default), it says `Nothing above 10 ms stands out.` and lists the slowest tests.

## Use it with an AI coding agent

Paste this into Claude Code, Codex or Cursor. It asks before installing anything and checks the result without the profiler.

<details>
<summary><strong>Show the prompt</strong></summary>

```text
Find what slows down our whole test suite
and fix its biggest cause safely. Ask
before installing Dawdle:
composer require --dev dawdle/dawdle

Profile the suite serially, with our usual
filters, and save the report:
vendor/bin/dawdle --out dawdle.json vendor/bin/phpunit
(or vendor/bin/pest, php artisan test).
Keep all data local.

Require schema dawdle/2 and runner_exit 0.
Check partial, totals.invalid_tests and
totals.clipped_tests. database_drivers
names the databases the tests really
used: never assume one from phpunit.xml
or .env, CI often overrides them. After
totals come
outside (when present: time outside test
cases, such as bootstrap) and excluded,
then findings, ranked by suite time: read
the first ten (jq '.findings[:10]'
dawdle.json, or the top of the file). Each
has a kind, a site, exposed_ns summed over
the suite, cases, files and advice. Start
from the first one, confirm its cause in
the code, and check the advice still fits
our tests before you follow it. Never sum
findings: exposed_ns is time at stake, not
a guaranteed saving.

Time several full runs WITHOUT Dawdle.
Make one change and repeat WITHOUT
profiling. Preserve cases, assertions and
isolation. Report medians and counts
before and after.
```

</details>

## More

- [Command options, CI and parallel tests](docs/usage.md)
- [Compare two runs](docs/diff.md) and [merge CI shards](docs/merge.md)
- [Read the JSON report](docs/report.md)
- [Supported versions and limits](docs/compatibility.md)
- [Fix an installation problem](docs/install.md#troubleshooting)
- [How much the profiler slows your tests](https://github.com/e-aleixandre/dawdle/blob/main/bench/README.md)
- [Another merged fix, in Mautic](https://github.com/mautic/mautic/pull/18673), and [more examples](https://dawdle.run)

Dawdle makes no network requests and has no telemetry. Reports leave out SQL and passwords, but they do contain file paths and test names: [check them before sharing](SECURITY.md#what-stays-local).

[Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md) · [MIT license](LICENSE)
