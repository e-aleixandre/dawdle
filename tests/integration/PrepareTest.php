<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Dawdle\Tests\Support\SqliteLock;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/SqliteLock.php';

final class PrepareTest extends TestCase
{
    private static ?SqliteLock $lock = null;

    public static function setUpBeforeClass(): void
    {
        // Keep the lock holder's SQL outside both measured cases.
        self::$lock = new SqliteLock(exclusive: true);
    }

    public static function tearDownAfterClass(): void
    {
        self::$lock = null;
    }

    public function testBlockedPrepareTimesOut(): void
    {
        $db = new PDO('sqlite:' . self::$lock->path, options: [PDO::ATTR_TIMEOUT => 1]);
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('database is locked');
        $db->prepare('SELECT name FROM sqlite_master');
    }

    public function testPrepareAndExecute(): void
    {
        $db = new PDO('sqlite::memory:');
        self::assertTrue($db->prepare('SELECT name FROM sqlite_master')->execute());
    }
}
