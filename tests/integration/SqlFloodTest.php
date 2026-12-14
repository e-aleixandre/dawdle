<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

/** Distinct statements fill the per-case template table exactly, then overflow it. */
final class SqlFloodTest extends TestCase
{
    public function testAtTheLimit(): void
    {
        self::assertSame(4096, self::distinctQueries(4096, false));
    }

    public function testBeyondTheLimit(): void
    {
        self::assertSame(20001, self::distinctQueries(20000, true));
    }

    private static function distinctQueries(int $count, bool $repeat): int
    {
        $db = new PDO('sqlite::memory:');
        $sum = 0;
        for ($i = 0; $i < $count; ++$i) {
            $sum += (int) ($db->query("SELECT $i")->fetchColumn() !== false);
        }
        if ($repeat) {
            // Seen before the table filled up: must still count as a repeat.
            $sum += (int) ($db->query('SELECT 0')->fetchColumn() !== false);
        }
        return $sum;
    }
}
