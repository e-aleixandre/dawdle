# Contributing to Dawdle

Use Linux or native Apple Silicon with a supported PHP CLI, matching `phpize` and `php-config`, Composer 2, Git, unzip, a C compiler, autoconf and make. The integration projects need DOM/XML, SimpleXML, XMLWriter, intl, mbstring, PDO SQLite, SQLite3, cURL, OpenSSL, Sodium and Argon2id support. Transport tests use ephemeral loopback sockets, not external services. Predis runs everywhere; install ext-redis for the additional phpredis checks (enabled in the PHP 8.2 CI job). See [the workflow](https://github.com/e-aleixandre/dawdle/blob/main/.github/workflows/ci.yml) for the exact build.

```sh
composer validate --strict --no-check-lock
composer install --no-scripts
sh tests/install.sh
composer analyse
composer test
DAWDLE_DIST_WORKTREE=1 composer test:dist
php bench/verify.php
```

`tests/install.sh` keeps PHPUnit 9 and Pest/PHPUnit 11 in separate Composer projects. On PHP 8.6 it uses a disposable lock with the compatible Diactoros version. The suite exercises the compiler, `phpize`, an inactive-module smoke test, real runner exit codes, case isolation, and database and framework adapters. `tests/artisan.sh` runs Laravel and Collision first with Pest, then with PHPUnit alone using an offline Composer project assembled from the installed packages. `composer test:dist` without the environment override tests **HEAD**, not uncommitted changes. It creates a clean project, installs a local ZIP through Composer and runs the installed CLI against real PHPUnit. Do not commit generated modules, vendor trees, cache files or reports.

## Adding an observation

1. Start with a real integration test and a negative control. Show which calls should count and which similarly named helpers must not. Include sensitive canaries if adding metadata.
2. In `ext/hooks.c`, add a rule for a specific function and declaring scope. Zend caches matches: put per-invocation checks in callbacks, and per-case evidence in `ext/evidence.c`. Avoid invoking user code, exporting argument values or retaining object references. Bound per-case state and reset it at each case boundary.
3. Assign the event to exactly one exclusive layer in `src/report.php`. Keep inclusive events separate. Define a useful signal only if the observation supports one; document units, thresholds and limits in [the JSON contract](docs/report.md).
4. Extend `tests/integration/check.php` to assert expected counts, balanced time and privacy. Exercise affected PHP versions with `-Wall -Wextra -Werror` and both compilers if possible. Check overhead using [the benchmark method](https://github.com/e-aleixandre/dawdle/blob/main/bench/README.md).

Keep changes focused. Explain the behavior, include commands and versions used, and update the changelog for user-facing changes. For security reports use the [private reporting guidance](SECURITY.md).
