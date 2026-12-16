<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

final class InfrastructureTest extends TestCase
{
    public function testKeyGenerationAndDerivation(): void
    {
        self::assertNotFalse(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']));
        self::assertNotEmpty(hash_pbkdf2('sha256', 'secret-canary', 'salt-canary', 100));
        self::assertSame(32, strlen(sodium_crypto_pwhash(32, 'secret-canary', 'salt-canary-1234', 2, 1024 * 1024)));
    }

    public function testPasswordHashIsSeparate(): void
    {
        self::assertNotEmpty(password_hash('password-canary', PASSWORD_BCRYPT, ['cost' => 4]));
    }

    public function testPasswordHashDefaultCost(): void
    {
        self::assertNotEmpty(password_hash('password-canary', PASSWORD_DEFAULT));
    }

    public function testPasswordHashStringCost(): void
    {
        // A cost read from the environment is a numeric string, which PHP uses; one out of range never hashes.
        self::assertNotEmpty(password_hash('password-canary', PASSWORD_BCRYPT, ['cost' => '5']));
        $this->expectException(\ValueError::class);
        password_hash('password-canary', PASSWORD_BCRYPT, ['cost' => 40]);
    }

    public function testScans(): void
    {
        $dir = sys_get_temp_dir() . '/secret-canary-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            self::assertSame(['.', '..'], scandir($dir));
            self::assertSame([], glob("$dir/*"));
            self::assertFalse((new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS))->valid());
        } finally {
            rmdir($dir);
        }
    }

    public function testFinder(): void
    {
        $finder = (new Finder())->files()->in(__DIR__)->name('InfrastructureTest.php');
        self::assertCount(1, $finder);
    }

    public function testNoBoundaries(): void
    {
        self::assertTrue(is_file(__FILE__));
        self::assertNotEmpty(hash('sha256', 'canary'));
        self::assertInstanceOf(Finder::class, (new Finder())->files());
    }
}
