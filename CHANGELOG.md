# Changelog

## Unreleased

- Separate outbound HTTP transport from client wrappers and flag Redis operations (including flushes and `KEYS`), key generation and derivation, mail delivery, Blade, synchronous Laravel jobs and directory scans. New `dawdle/1` signals include call counts and caller sites without recording arguments.
- Compare saved reports with `dawdle diff`, including JSON output and optional CI regression thresholds, without building the native module.
- Profile serial `php artisan test` through Laravel Collision, keeping the command’s exit code and JSON output separate from runner logs.
- Build locally on Apple Silicon and test natively on macOS arm64 and Linux aarch64 with PHP 8.4.
- Add a copyable workflow for coding agents and simplify installation via Packagist.
- Flag possible N+1 reads separately for HTTP requests and test bodies, and show Eloquent and Doctrine lazy-loading sites.
- Profile Laravel and Foundry factory cascades by class, distinguishing top-level builds from nested calls and reporting maximum depth.

## v0.1.0 — 2026-12-13

- Profile serial PHPUnit and Pest cases locally with a native PHP CLI observer on Linux, PHP 8.2–8.6.
- Rank slow tests and attribute time to framework setup, database work, fixtures, hashing, sleeps and other selected operations.
- Export the `dawdle/1` JSON report, including runner time, per-file totals, bounded findings and explicitly excluded cases.
- Choose the PHP binary and build a checked module in a private cache, without global PHP configuration.
