<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

/** Same setup shape in three cases; three other cases each build a different one. */
final class IsolatedFixtureTest extends TestCase
{
    /** Rows of the shared shape. Enough work to stay most of a case whose isolated
     * process also compiles PHPUnit, and it slows down with a busy host as that does. */
    private const ROWS = 30000;

    private PDO $db;

    protected function setUp(): void
    {
        // Leave headroom for cold PHPUnit code after setup, particularly in an isolated process.
        usleep(120_000);
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE notes (id INTEGER)');
        $rows = self::ROWS + (str_starts_with($this->name(), 'testSame') ? 0 : strlen($this->name()));
        $insert = $this->db->prepare('INSERT INTO notes VALUES (?)');
        for ($i = 0; $i < $rows; ++$i) {
            $insert->execute([$i]);
        }
    }

    public function testSameA(): void
    {
        self::assertSame(self::ROWS, $this->rows());
    }

    public function testSameB(): void
    {
        self::assertSame(self::ROWS, $this->rows());
    }

    public function testSameC(): void
    {
        self::assertSame(self::ROWS, $this->rows());
    }

    public function testOne(): void
    {
        self::assertSame(self::ROWS + 7, $this->rows());
    }

    public function testTwo22(): void
    {
        self::assertSame(self::ROWS + 9, $this->rows());
    }

    public function testThree333(): void
    {
        self::assertSame(self::ROWS + 12, $this->rows());
    }

    private function rows(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn();
    }
}
