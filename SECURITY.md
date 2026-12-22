# Security policy

## Reporting a vulnerability

Please do not post exploit details, raw reports or private paths in public issues. Use [GitHub private vulnerability reporting](https://github.com/e-aleixandre/dawdle/security/advisories/new) when available. If it is unavailable, contact the [maintainer](https://github.com/e-aleixandre) privately through the contact listed on their profile, or open a **contact request only**, without vulnerability details, to arrange a private channel.

Include the Dawdle and PHP versions, CLI build (NTS/ZTS), operating system and a minimal sanitized reproducer. Describe the impact and whether the compiler, cache, native extension or report is involved.

## Supported versions

Security fixes target the latest release and `main`. During 0.x, patches preserve documented CLI options and exit behavior; breaking CLI changes or dropping a PHP minor require a new minor release. Consumers of `dawdle/2` should accept additional fields. Incompatible JSON changes require a new schema identifier. The text summary and internal trace format are not stable interfaces.

The [compatibility table](docs/compatibility.md) describes tested builds. New PHP minors are enabled only after native and integration checks. Use the latest security patch of an upstream-supported PHP branch. Dawdle support does not extend upstream support for PHP, test runners or frameworks.

## Trust boundary

Dawdle runs native code and launches your tests as your current user. Use a trusted checkout, toolchain, environment, runner and private cache. Do not share a writable cache across trust boundaries or supply an untrusted `DAWDLE_SO`. Run untrusted projects only in an isolated environment. File paths and test names in reports and runner output may disclose project information.

## What stays local

Dawdle makes **no network requests**. Measurements go to a private temporary directory, one trace per test process, written as each case ends. A temporary `.ini` loads the extension in Artisan and worker processes; the serial runner's own children start without it. Dawdle removes the temporary files on normal and error returns. Reports omit SQL, SQL hashes, parameters, passwords, dataset values and environment contents. Paths, class or method names and Pest descriptions encoded as methods can still be sensitive. Review reports before sharing. Your test process is not sandboxed; its own output, network traffic and side effects are unchanged.
