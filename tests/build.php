<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/cli.php';

use function Dawdle\{compileModule, linuxToolchainHint, options, profilerWarning};

function expect(bool $ok, string $test): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $test\n");
        exit(1);
    }
}

$version = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$ubuntu = "NAME=\"Ubuntu\"\nID=ubuntu\nID_LIKE=debian\n";
$debian = "NAME=\"Debian GNU/Linux\"\nID=debian\n";
$alpine = "NAME=\"Alpine Linux\"\nID=alpine\n";
$fedora = "NAME=\"Fedora Linux\"\nID=fedora\n";

if (PHP_OS_FAMILY === 'Linux') {
    expect(
        linuxToolchainHint($ubuntu, '/usr/bin/php8.3', '') === " Run (as root or with sudo): apt-get install build-essential php{$version}-dev",
        'Ubuntu distro PHP recommends apt-get with exact PHP version'
    );
    expect(
        linuxToolchainHint($debian, '/usr/bin/php', '') === " Run (as root or with sudo): apt-get install build-essential php{$version}-dev",
        'Debian distro PHP recommends apt-get with exact PHP version'
    );
    expect(
        linuxToolchainHint($debian, '/usr/local/bin/php', '') === '',
        'Official Debian PHP image (/usr/local/bin/php) does not recommend phpX.Y-dev'
    );
    expect(
        linuxToolchainHint($ubuntu, '/opt/php/bin/php', '') === '',
        'Custom PHP on Ubuntu does not recommend phpX.Y-dev'
    );
    expect(
        linuxToolchainHint($alpine, '/usr/local/bin/php', 'autoconf gcc libc-dev make') === ' Run: apk add --no-cache $PHPIZE_DEPS',
        'Official Alpine image recommends apk add --no-cache $PHPIZE_DEPS'
    );
    expect(
        linuxToolchainHint($alpine, '/usr/bin/php', '') === '',
        'Alpine without PHPIZE_DEPS falls back to generic hint'
    );
    expect(
        linuxToolchainHint($fedora, '/usr/bin/php', '') === '',
        'Unrecognized Linux falls back to generic hint'
    );
} else {
    expect(linuxToolchainHint($ubuntu, '/usr/bin/php', 'gcc') === '', 'Non-Linux does not emit Linux hint');
}

// The install command from linuxToolchainHint() must reach the user-facing error of compileModule().
$prevConfig = getenv('PHP_CONFIG');
$prevCc = getenv('CC');
putenv('PHP_CONFIG=absent-php-config');
putenv('CC=absent-cc');
try {
    $thrown = '';
    try {
        compileModule('/dev/null');
    } catch (RuntimeException $e) {
        $thrown = $e->getMessage();
    }
    expect(str_contains($thrown, 'Missing absent-php-config and absent-cc.'), 'both missing tools reported in one error');
    $expectedHint = linuxToolchainHint();
    if ($expectedHint !== '') {
        expect(str_contains($thrown, $expectedHint), 'install command reaches compileModule error');
    } else {
        expect(!str_contains($thrown, "php{$version}-dev"), 'non-distro PHP error does not suggest phpX.Y-dev');
    }
} finally {
    putenv($prevConfig === false ? 'PHP_CONFIG' : "PHP_CONFIG=$prevConfig");
    putenv($prevCc === false ? 'CC' : "CC=$prevCc");
}

// Active profiler warnings must give working disable instructions, including the leading colon for pcov.
$xdebug = profilerWarning(['Xdebug']);
expect(str_contains($xdebug, 'Xdebug is active') && str_contains($xdebug, 'XDEBUG_MODE=off'), 'Xdebug warning gives XDEBUG_MODE=off');
$pcov = profilerWarning(['pcov']);
expect(
    str_contains($pcov, 'pcov is active')
        && str_contains($pcov, 'pcov.enabled=0')
        && str_contains($pcov, 'PHP_INI_SCAN_DIR=:/')
        && str_contains($pcov, 'leading colon'),
    'pcov warning gives PHP_INI_SCAN_DIR with leading colon'
);
$both = profilerWarning(['Xdebug', 'pcov']);
expect(
    str_contains($both, 'Xdebug and pcov are active')
        && str_contains($both, 'XDEBUG_MODE=off')
        && str_contains($both, 'PHP_INI_SCAN_DIR=:/')
        && str_contains($both, 'leading colon'),
    'combined warning covers both Xdebug and pcov'
);

// Missing runner reports its path and suggests --children.
$runnerError = '';
try {
    options(['vendor/bin/pest-missing']);
} catch (InvalidArgumentException $e) {
    $runnerError = $e->getMessage();
}
expect(
    $runnerError === 'Runner not found: vendor/bin/pest-missing. Check the path or install it. For a script or tool that starts them, use --children.',
    'missing runner reports path, install hint and --children'
);

echo "OK: build toolchain hints, profiler warnings and missing runner message\n";
