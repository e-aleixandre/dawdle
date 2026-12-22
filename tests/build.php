<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/build.php';

use function Dawdle\linuxToolchainHint;

function expect(bool $ok, string $test): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $test\n");
        exit(1);
    }
}

$ubuntu = "NAME=\"Ubuntu\"\nID=ubuntu\nID_LIKE=debian\n";
$debian = "NAME=\"Debian GNU/Linux\"\nID=debian\n";
$alpine = "NAME=\"Alpine Linux\"\nID=alpine\n";
$fedora = "NAME=\"Fedora Linux\"\nID=fedora\n";

expect(
    linuxToolchainHint($ubuntu, '/usr/bin/php8.3', '8.3', '', 'Linux') === ' Run: apt-get install build-essential php8.3-dev',
    'Ubuntu distro PHP recommends apt-get with exact PHP version'
);
expect(
    linuxToolchainHint($debian, '/usr/bin/php', '8.4', '', 'Linux') === ' Run: apt-get install build-essential php8.4-dev',
    'Debian distro PHP recommends apt-get with exact PHP version'
);
expect(
    linuxToolchainHint($debian, '/usr/local/bin/php', '8.4', '', 'Linux') === '',
    'Official Debian PHP image (/usr/local/bin/php) does not recommend phpX.Y-dev'
);
expect(
    linuxToolchainHint($ubuntu, '/opt/php/bin/php', '8.5', '', 'Linux') === '',
    'Custom PHP on Ubuntu does not recommend phpX.Y-dev'
);
expect(
    linuxToolchainHint($alpine, '/usr/local/bin/php', '8.4', 'autoconf gcc libc-dev make', 'Linux') === ' Run: apk add --no-cache $PHPIZE_DEPS',
    'Official Alpine image recommends apk add --no-cache $PHPIZE_DEPS'
);
expect(
    linuxToolchainHint($alpine, '/usr/bin/php', '8.4', '', 'Linux') === '',
    'Alpine without PHPIZE_DEPS falls back to generic hint'
);
expect(
    linuxToolchainHint($fedora, '/usr/bin/php', '8.4', '', 'Linux') === '',
    'Unrecognized Linux falls back to generic hint'
);
expect(
    linuxToolchainHint($ubuntu, '/usr/bin/php8.3', '8.3', 'gcc', 'Darwin') === '',
    'macOS does not emit Linux hint'
);

echo "OK: build toolchain hints\n";
