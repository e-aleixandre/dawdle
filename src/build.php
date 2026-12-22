<?php

declare(strict_types=1);

namespace Dawdle;

use RuntimeException;

function isMac(): bool
{
    return PHP_OS_FAMILY === 'Darwin';
}

/** Extra next-step advice, only where the platform has a well-known remedy. */
function macHint(string $advice): string
{
    return isMac() ? " $advice" : '';
}

/** The /usr/bin/cc shim exists on every Mac but only works with Command Line Tools. */
function commandLineToolsMissing(string $cc): bool
{
    if (!isMac() || dirname($cc) !== '/usr/bin' || !is_executable('/usr/bin/xcode-select')) {
        return false;
    }
    $proc = proc_open(['/usr/bin/xcode-select', '-p'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    return !is_resource($proc) || proc_close($proc) !== 0;
}

/**
 * Exact install command for Linux environments whose package layout is known.
 * Distro PHP on Debian/Ubuntu lives under /usr/bin; official Alpine PHP images set PHPIZE_DEPS.
 */
function linuxToolchainHint(
    ?string $osRelease = null,
    string $phpBinary = PHP_BINARY,
    string $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    ?string $phpizeDeps = null,
    string $osFamily = PHP_OS_FAMILY,
): string {
    if ($osFamily !== 'Linux') {
        return '';
    }
    $osRelease ??= @file_get_contents('/etc/os-release') ?: '';
    $ids = [];
    foreach (preg_split('/\R/', $osRelease) ?: [] as $line) {
        if (preg_match('/^(ID|ID_LIKE)=(.*)$/', trim($line), $match)) {
            $value = trim($match[2], " \t\"'");
            foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $id) {
                $ids[] = strtolower($id);
            }
        }
    }
    $deps = $phpizeDeps ?? (getenv('PHPIZE_DEPS') ?: '');
    if (in_array('alpine', $ids, true) && $deps !== '') {
        return ' Run: apk add --no-cache $PHPIZE_DEPS';
    }
    if ((in_array('debian', $ids, true) || in_array('ubuntu', $ids, true)) && dirname($phpBinary) === '/usr/bin') {
        return " Run: apt-get install build-essential php{$phpVersion}-dev";
    }
    return '';
}

/** A tool name is a single executable, never a shell expression. */
function findExecutable(string $name): ?string
{
    $candidates = str_contains($name, '/') ? [$name] : array_map(
        static fn(string $dir): string => "$dir/$name",
        explode(PATH_SEPARATOR, (string) getenv('PATH'))
    );
    foreach ($candidates as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/** A tool name is a single executable, never a shell expression. */
function executable(string $name, string $hint): string
{
    return findExecutable($name) ?? throw new RuntimeException("Missing $name. $hint");
}

/** @param non-empty-list<string> $args */
function tool(array $args, string $failure): string
{
    $proc = proc_open($args, [STDIN, ['pipe', 'w'], STDERR], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException($failure);
    }
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || $result === false) {
        throw new RuntimeException($failure);
    }
    return trim($result);
}

/** Quietly tells whether this PHP can load the module and it reports the expected version. */
function moduleLoads(string $path): bool
{
    $proc = proc_open([PHP_BINARY, '-n', '-d', "extension=$path", '-r',
        'exit(phpversion("dawdle") === ' . var_export(VERSION, true) . ' ? 0 : 1);'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    return is_resource($proc) && proc_close($proc) === 0;
}

function checkModule(string $path): void
{
    if (!moduleLoads($path)) {
        throw new RuntimeException('Cannot load Dawdle. Check PHP version, module ABI, permissions and noexec mounts.'
            . macHint('On macOS also check that PHP and the compiler target the same architecture (arm64).'));
    }
}

/**
 * Run the C compiler quietly; surface its complete output only when it fails.
 * Capturing through a temporary file avoids pipe deadlocks and preserves errors under `> log 2>&1`.
 * @param non-empty-list<string> $args
 */
function compile(array $args, string $failure): void
{
    $log = tmpfile();
    $descriptors = is_resource($log)
        ? [['file', '/dev/null', 'r'], $log, $log]
        : [['file', '/dev/null', 'r'], STDERR, STDERR];
    $proc = proc_open($args, $descriptors, $pipes);
    if (!is_resource($proc)) {
        if (is_resource($log)) {
            fclose($log);
        }
        throw new RuntimeException($failure);
    }
    $rc = proc_close($proc);
    if ($rc !== 0) {
        if (is_resource($log)) {
            rewind($log);
            $output = stream_get_contents($log);
            fclose($log);
            if ($output !== false && $output !== '') {
                fwrite(STDERR, $output);
                if (!str_ends_with($output, "\n")) {
                    fwrite(STDERR, "\n");
                }
            }
        }
        throw new RuntimeException($failure);
    }
    if (is_resource($log)) {
        fclose($log);
    }
}

/**
 * php-config belonging to the selected PHP: explicit PHP_CONFIG, else the one
 * next to the binary (php8.3 -> php-config8.3), else the one in PATH.
 */
function findPhpConfig(string $hint): ?string
{
    $explicit = getenv('PHP_CONFIG');
    if ($explicit !== false && $explicit !== '') {
        $config = findExecutable($explicit);
        if ($config === null) {
            return null;
        }
        $version = tool([$config, '--vernum'], 'php-config --vernum failed.');
        if ($version !== (string) PHP_VERSION_ID) {
            throw new RuntimeException("php-config ($version) does not match PHP " . PHP_VERSION . ". $hint");
        }
        return $config;
    }
    $dir = dirname(PHP_BINARY);
    $name = basename(PHP_BINARY);
    $candidates = [];
    if (str_starts_with($name, 'php')) {
        $candidates[] = "$dir/php-config" . substr($name, 3);
    }
    $candidates[] = "$dir/php-config";
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $path) {
        if ($path !== '') {
            $candidates[] = "$path/php-config";
        }
    }
    $found = null;
    foreach (array_unique($candidates) as $candidate) {
        if (!is_file($candidate) || !is_executable($candidate)) {
            continue;
        }
        $version = tool([$candidate, '--vernum'], 'php-config --vernum failed.');
        if ($version === (string) PHP_VERSION_ID) {
            return $candidate;
        }
        $found ??= $version;
    }
    if ($found !== null) {
        throw new RuntimeException("php-config ($found) does not match PHP " . PHP_VERSION . ". $hint");
    }
    return null;
}

/** @return list<string> The module's C sources or headers, in a stable order. */
function moduleFiles(string $extension): array
{
    $files = glob(__DIR__ . "/../ext/*.$extension") ?: [];
    sort($files);
    return $files;
}

function compileModule(string $target): void
{
    $linux = linuxToolchainHint();
    $configHint = 'Install the matching PHP development headers or set PHP_CONFIG.' . $linux
        . macHint('If Laravel Herd lacks headers, use --php with Homebrew PHP (brew install php) and its php-config.');
    $explicitConfig = getenv('PHP_CONFIG');
    $configName = ($explicitConfig !== false && $explicitConfig !== '') ? $explicitConfig : 'php-config';
    $ccName = getenv('CC') ?: 'cc';
    $config = findPhpConfig($configHint);
    $cc = findExecutable($ccName);
    if ($config === null && $cc === null) {
        throw new RuntimeException("Missing $configName and $ccName. Install the matching PHP development headers and a C compiler, or set PHP_CONFIG and CC."
            . $linux
            . macHint('On macOS run: xcode-select --install. If Laravel Herd lacks headers, use --php with Homebrew PHP (brew install php) and its php-config.'));
    }
    if ($config === null) {
        throw new RuntimeException("Missing $configName. $configHint");
    }
    if ($cc === null) {
        throw new RuntimeException("Missing $ccName. Install a C compiler or set CC." . $linux . macHint('On macOS run: xcode-select --install'));
    }
    if (commandLineToolsMissing($cc)) {
        throw new RuntimeException('Apple Command Line Tools are missing (C compiler). Run: xcode-select --install, then retry.');
    }
    $includes = preg_split('/\s+(?=-I)/', tool([$config, '--includes'], 'Cannot locate PHP headers.'));
    if (!$includes || !str_starts_with($includes[0], '-I')) {
        throw new RuntimeException('Invalid php-config --includes; install PHP development headers.');
    }
    // Mach-O modules resolve Zend symbols from the php binary when loaded.
    $link = isMac() ? ['-bundle', '-undefined', 'dynamic_lookup'] : ['-shared'];
    compile([$cc, '-O3', '-fPIC', ...$link, '-DCOMPILE_DL_DAWDLE=1', ...$includes,
        ...moduleFiles('c'), '-o', $target], 'Compilation failed; see compiler output above.'
        . macHint('If the compiler is missing or outdated, run: xcode-select --install'));
    checkModule($target);
}

/** Never load a shared object from a writable-by-others or foreign cache. */
function modulePath(string $scratch): string
{
    $override = getenv('DAWDLE_SO');
    if ($override !== false && $override !== '') {
        $path = realpath($override);
        if (!$path || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('DAWDLE_SO must point to a readable module for this PHP build.');
        }
        checkModule($path);
        return $path;
    }

    $home = getenv('HOME');
    $fallback = $home ? ($home . (isMac() ? '/Library/Caches' : '/.cache')) : '';
    $base = getenv('XDG_CACHE_HOME') ?: $fallback;
    $cache = "$base/dawdle";
    if (!str_starts_with($base, '/') || (!is_dir($cache) && !@mkdir($cache, 0700, true) && !is_dir($cache))
        || is_link($cache) || fileowner($cache) !== fileowner($scratch) || (fileperms($cache) & 0077) !== 0) {
        // Read-only containers and shared caches still work, without reuse.
        compileModule("$scratch/dawdle.so");
        return "$scratch/dawdle.so";
    }

    $sources = array_map(static fn(string $file): string => basename($file) . '=' . hash_file('sha256', $file),
        [...moduleFiles('c'), ...moduleFiles('h')]);
    $key = hash('sha256', implode(':', [VERSION, hash_file('sha256', __FILE__), PHP_BINARY, PHP_VERSION, PHP_DEBUG, PHP_ZTS, php_uname('m'),
        ...$sources]));
    $path = "$cache/$key.so";
    if (!is_link($path) && is_file($path) && fileowner($path) === fileowner($scratch)
        && (fileperms($path) & 0022) === 0 && moduleLoads($path)) {
        return $path;
    }
    // Missing, foreign or no longer loadable (e.g. PHP rebuilt in place): replace it.
    // Concurrent first runs can build independently. Only publish complete modules.
    $stage = $cache . '/build-' . bin2hex(random_bytes(12)) . '.so';
    try {
        compileModule($stage);
        if (!rename($stage, $path)) {
            throw new RuntimeException('Cannot cache module; set XDG_CACHE_HOME to a writable private path.');
        }
    } finally {
        if (is_file($stage)) {
            unlink($stage);
        }
    }
    return $path;
}
