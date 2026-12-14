<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PDO;
use PHPUnit\Framework\TestCase;

/** Same setup shape in three cases; three other cases each build a different one. */
final class IsolatedFixtureTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE notes (id INTEGER)');
        $rows = str_starts_with($this->name(), 'testSame') ? 3 : strlen($this->name());
        for ($i = 0; $i < $rows; ++$i) {
            $this->db->exec("INSERT INTO notes VALUES ($i)");
        }
        // Dominate the case even when its isolated process also autoloads under load.
        usleep(80_000);
    }

    public function testSameA(): void
    {
        self::assertSame(3, $this->rows());
    }

    public function testSameB(): void
    {
        self::assertSame(3, $this->rows());
    }

    public function testSameC(): void
    {
        self::assertSame(3, $this->rows());
    }

    public function testOne(): void
    {
        self::assertSame(7, $this->rows());
    }

    public function testTwo22(): void
    {
        self::assertSame(9, $this->rows());
    }

    public function testThree333(): void
    {
        self::assertSame(12, $this->rows());
    }

    private function rows(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn();
    }
}
