#!/bin/sh
# Real distribution test: git archive (honouring .gitattributes) -> local Composer
# dist zip over file:// -> clean `composer require` -> --build -> real PHPUnit run.
# No network, no Packagist. Project, HOME, cache and report paths contain spaces
# (the zip path does not: file:// URLs are not percent-decoded consistently).
#
# Environment:
#   DAWDLE_DIST_TREEISH   tree-ish to archive (default: HEAD).
#   DAWDLE_DIST_WORKTREE  set to 1 to archive the working tree (respecting
#                         .gitignore) before the first commit. Objects go to a
#                         temporary object directory; the repository is untouched.
#   DAWDLE_DIST_RUNNER    project whose vendor/ has PHPUnit (default: tests/projects/orm).
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
cd "$root"
umask 077
tmp=$(mktemp -d "${TMPDIR:-/tmp}/dawdle-dist.XXXXXXXX")
trap 'rm -rf -- "$tmp"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
tmp=$(CDPATH= cd -- "$tmp" && pwd -P)
unset DAWDLE_SO DAWDLE_NEGATIVE
fail() { echo "dist: $*" >&2; exit 1; }

runner_project=${DAWDLE_DIST_RUNNER:-$root/tests/projects/orm}
command -v composer >/dev/null 2>&1 || { echo "dist: Composer not found" >&2; exit 2; }
command -v unzip >/dev/null 2>&1 || { echo 'dist: unzip not found' >&2; exit 2; }
test -x "$runner_project/vendor/bin/phpunit" && test -f "$runner_project/vendor/autoload.php" || {
    echo "dist: PHPUnit not installed in $runner_project (run composer install -d there)" >&2; exit 2;
}

# Resolve what to archive.
if [ "${DAWDLE_DIST_WORKTREE:-}" = 1 ]; then
    mkdir "$tmp/objects"
    gitobjs=$(CDPATH= cd -- "$(git rev-parse --git-path objects)" && pwd)
    export GIT_OBJECT_DIRECTORY="$tmp/objects" GIT_ALTERNATE_OBJECT_DIRECTORIES="$gitobjs"
    treeish=$(GIT_INDEX_FILE="$tmp/index" sh -c 'git add -A . && git write-tree')
else
    treeish=${DAWDLE_DIST_TREEISH:-HEAD}
    git rev-parse --verify --quiet "$treeish^{tree}" >/dev/null || fail "cannot resolve $treeish (no commit yet? use DAWDLE_DIST_WORKTREE=1)"
fi

version=0.10.0
# Every module source and header the build compiles.
module='ext/config.m4 ext/dawdle.c ext/evidence.c ext/hooks.c ext/php_dawdle.h ext/probe.c ext/probe.h ext/records.c ext/trace.c ext/trace.h'
mkdir "$tmp/dist" "$tmp/home dir" "$tmp/composer-home" "$tmp/composer-cache"
zip="$tmp/dist/dawdle-$version.zip"
git archive --format=zip -o "$zip" "$treeish"

# .gitattributes export-ignore must be applied; shipped files must be present.
listing=$(unzip -Z1 "$zip")
for f in bin/dawdle composer.json src/cli.php src/build.php $module LICENSE README.md; do
    printf '%s\n' "$listing" | grep -Fxq "$f" || fail "dist zip lacks $f"
done
if printf '%s\n' "$listing" | grep -Eq '^(tests|bench|\.github|\.gitattributes|\.gitignore)(/|$)'; then
    fail 'dist zip contains export-ignored paths'
fi
unzip -Zl "$zip" bin/dawdle | grep -q '^-..x' || fail 'bin/dawdle lost its executable bit in the zip'

# Package metadata comes from the archived composer.json plus a dist URL.
unzip -p "$zip" composer.json >"$tmp/package.json"
mkdir "$tmp/my project"
php -r '
    [$_, $pkgFile, $zip, $version, $out] = $argv;
    $p = json_decode(file_get_contents($pkgFile), true, flags: JSON_THROW_ON_ERROR);
    unset($p["scripts"]);
    $p["version"] = $version;
    $p["dist"] = ["type" => "zip", "url" => "file://" . $zip];
    file_put_contents($out, json_encode([
        "repositories" => [["type" => "package", "package" => [$p]], ["packagist.org" => false]],
        "config" => ["allow-plugins" => new stdClass],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
' "$tmp/package.json" "$zip" "$version" "$tmp/my project/composer.json"

export HOME="$tmp/home dir" COMPOSER_HOME="$tmp/composer-home" COMPOSER_CACHE_DIR="$tmp/composer-cache"
export COMPOSER_NO_INTERACTION=1 COMPOSER_DISABLE_NETWORK=1 COMPOSER_ALLOW_SUPERUSER=1
export XDG_CACHE_HOME="$tmp/cache dir"
cd "$tmp/my project"
composer require --dev "dawdle/dawdle:$version" --no-progress --no-audit >"$tmp/composer.log" 2>&1 || {
    cat "$tmp/composer.log" >&2; fail 'composer require failed'; }

pkg=vendor/dawdle/dawdle
test -d "$pkg" || fail 'package not installed'
test -z "$(find vendor -type l ! -path 'vendor/bin/*' ! -path 'vendor/composer/*')" || fail 'installed tree contains symlinks'
test -x "$pkg/bin/dawdle" || fail 'installed bin/dawdle is not executable'
test -x vendor/bin/dawdle || fail 'vendor/bin/dawdle is not executable'
for f in $module src/cli.php; do
    test -f "$pkg/$f" || fail "installed package lacks $f"
done
for p in tests bench .github .gitattributes; do
    test ! -e "$pkg/$p" || fail "installed package contains $p"
done

vendor/bin/dawdle --help --php /missing | grep -q -- '--min-ms' || fail 'installed help missing'
so=$(vendor/bin/dawdle --build) || fail '--build failed'
test -f "$so" || fail "--build did not print a module path: $so"
case "$so" in "$tmp/cache dir"/dawdle/*.so) ;; *) fail "module outside the private cache: $so" ;; esac
test "$(CC=not-a-compiler vendor/bin/dawdle --build)" = "$so" || fail 'cache was not reused'

mkdir tests
cp "$root/tests/fixtures/ExitTest.php" tests/ExitTest.php
vendor/bin/dawdle --format json --min-ms 0 --out "$tmp/report with spaces.json" \
    "$runner_project/vendor/bin/phpunit" --no-configuration \
    --bootstrap "$runner_project/vendor/autoload.php" tests/ExitTest.php >"$tmp/run.out" 2>"$tmp/run.err" || {
    cat "$tmp/run.err" "$tmp/run.out" >&2; fail 'profiled run failed'; }
grep -q 'PHPUnit' "$tmp/run.err" || fail 'runner output missing'
cmp "$tmp/run.out" "$tmp/report with spaces.json" || fail 'stdout and --out differ'
php -r '$j=json_decode(file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR); exit($j->schema==="dawdle/2" && $j->totals->tests===1 && !$j->runner_exit ? 0 : 1);' "$tmp/report with spaces.json" \
    || fail 'invalid report'

cd "$root"
echo 'OK: dist zip -> composer require -> bin, ext, build, real run'
