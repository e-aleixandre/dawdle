#!/bin/sh
# An orchestrator that is not PHP: two independent PHPUnit runs, one after
# the other, then an exit status of its own.
set -eu
vendor/bin/phpunit --no-configuration --do-not-cache-result "$1"
vendor/bin/phpunit --no-configuration --do-not-cache-result "$2"
exit "${SUITES_EXIT:-0}"
