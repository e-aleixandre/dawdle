# Sourced by install.sh and run.sh: the fixture projects this PHP runs.
# orm and modern pin earlier majors (PHPUnit 9 and 11, Pest 3, Laravel 12,
# Doctrine ORM 2) on every supported PHP. orm-latest and modern-latest pin the
# current ones (PHPUnit 12, Pest 4, Laravel 13, Doctrine ORM 3 with DBAL 4):
# they need PHP 8.3, and Pest 4 with its ParaTest stops at PHP 8.5. With
# UNLOCKED_FIXTURES=1, the -latest projects take the newest stable releases
# this PHP supports instead of their locks.
php_id=$(php -r 'echo PHP_VERSION_ID;')
projects='orm modern'
if [ "$php_id" -ge 80300 ]; then
    projects="$projects orm-latest"
    if [ "$php_id" -lt 80600 ] || [ -n "${UNLOCKED_FIXTURES-}" ]; then
        projects="$projects modern-latest"
    fi
fi
