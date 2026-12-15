<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use Fiber;
use PDO;
use PHPUnit\Framework\TestCase;

/** A schema statement that setUp starts in a fiber and suspends from a SQLite function: tearDown resumes it, or it outlives the case. */
final class FiberResetTest extends TestCase
{
    /** @var list<Fiber> */
    private static array $kept = [];
    private ?Fiber $fiber;

    protected function setUp(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->sqliteCreateFunction('pause', static function (int $i): int {
            Fiber::suspend();
            return $i;
        });
        $this->fiber = new Fiber(static fn() => $db->exec('CREATE TABLE t AS WITH RECURSIVE n(i) AS'
            . ' (SELECT 1 UNION ALL SELECT i + 1 FROM n LIMIT 100000) SELECT CASE WHEN i = 100000 THEN pause(i) ELSE i END AS x FROM n'));
        $this->fiber->start();
    }

    protected function tearDown(): void
    {
        $this->fiber?->resume();
    }

    public function testStatementWaitsSuspended(): void
    {
        self::assertTrue($this->fiber?->isSuspended());
    }

    public function testStatementOutlivesTheCase(): void
    {
        self::$kept[] = $this->fiber;
        $this->fiber = null;
        self::assertCount(1, self::$kept);
    }
}
