#!/bin/sh
# Install each fixture project separately; never override platform checks.
set -eu
cd "$(dirname "$0")"
. ./projects.sh
cd projects
for suite in $projects; do (
    cd "$suite"
    # Alternative manifests are disposable copies beside the real one.
    alternative() {
        export COMPOSER=".$1-$$.json"
        trap 'rm -f -- "$COMPOSER" "${COMPOSER%.json}.lock"' EXIT
        cp composer.json "$COMPOSER"
    }
    case $suite in
    *-latest)
        if [ -n "${UNLOCKED_FIXTURES-}" ]; then
            # The newest stable release of every package that resolves on this PHP.
            alternative unlocked
            php -r '
                $j = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
                foreach ($j["require-dev"] as $name => &$constraint) {
                    $constraint = $name === "dawdle/dawdle" ? $constraint : "*";
                }
                unset($j["config"]["platform"]);
                $j["config"] = (object) $j["config"];
                file_put_contents($argv[1], json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            ' "$COMPOSER"
            composer update --no-install --no-progress --no-interaction --no-scripts --no-audit
        fi ;;
    modern)
        if [ "$php_id" -ge 80600 ]; then
            # Diactoros 3.9 supports 8.2-8.5; 3.10 supports 8.3-8.6. Change only
            # that transitive dependency in a copy of the fixture lock.
            alternative php86
            cp composer.lock "${COMPOSER%.json}.lock"
            composer config platform.php 8.6.0
            composer update laminas/laminas-diactoros:3.10.1 --no-install --no-progress --no-interaction --no-scripts --no-audit
        fi ;;
    esac
    composer install --prefer-dist --no-progress --no-interaction --no-scripts
    composer check-platform-reqs
    if [ -n "${UNLOCKED_FIXTURES-}" ]; then
        composer show --direct
    fi
); done
