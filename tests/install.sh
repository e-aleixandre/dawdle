#!/bin/sh
# Keep the PHPUnit 9 and Pest projects separate; never override platform checks.
set -eu
cd "$(dirname "$0")/projects"
for suite in orm modern; do (
    cd "$suite"
    if [ "$suite" = modern ] && php -r 'exit(PHP_VERSION_ID >= 80600 ? 0 : 1);'; then
        # Diactoros 3.9 supports 8.2-8.5; 3.10 supports 8.3-8.6. Change only
        # that transitive dependency in a disposable copy of the fixture lock.
        export COMPOSER=".php86-$$.json"
        trap 'rm -f -- "$COMPOSER" "${COMPOSER%.json}.lock"' EXIT
        cp composer.json "$COMPOSER"
        cp composer.lock "${COMPOSER%.json}.lock"
        composer config platform.php 8.6.0
        composer update laminas/laminas-diactoros:3.10.1 --no-install --no-progress --no-interaction --no-scripts --no-audit
    fi
    composer install --prefer-dist --no-progress --no-interaction --no-scripts
    composer check-platform-reqs
); done
