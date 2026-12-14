# Security policy

## Reporting a vulnerability

Please do not post exploit details, raw reports or private paths in public issues. Use [GitHub private vulnerability reporting](https://github.com/e-aleixandre/dawdle/security/advisories/new) when available. If it is unavailable, contact the [maintainer](https://github.com/e-aleixandre) privately through the contact listed on their profile, or open a **contact request only**, without vulnerability details, to arrange a private channel.

Include the Dawdle and PHP versions, CLI build (NTS/ZTS), operating system and a minimal sanitized reproducer. Describe the impact and whether the compiler, cache, native extension or report is involved.

## Supported versions

Security fixes target the latest 0.2.x release and `main`. During 0.x, patches preserve documented CLI options and exit behavior; breaking CLI changes or dropping a PHP minor require a new minor release. Consumers of `dawdle/2` should accept additional fields. Incompatible JSON changes require a new schema identifier. The text summary and internal trace format are not stable interfaces.

The [compatibility table](README.md#compatibility-and-scope) describes tested builds. New PHP minors are enabled only after native and integration checks. Use the latest security patch of an upstream-supported PHP branch. Dawdle support does not extend upstream support for PHP, test runners or frameworks.

## Trust boundary

Dawdle runs native code and launches your tests as your current user. Use a trusted checkout, toolchain, environment, runner and private cache. Do not share a writable cache across trust boundaries or supply an untrusted `DAWDLE_SO`. Run untrusted projects only in an isolated environment. File paths and test names in reports and runner output may disclose project information.
