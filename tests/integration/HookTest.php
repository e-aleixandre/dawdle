<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PDO;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

trait DatabaseHooks
{
    private PDO $db;

    #[Before]
    protected function buildFixture(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE notes (id INTEGER)');
        // Most of each case, even when a busy host slows the rest of it several times over.
        usleep(60_000);
    }

    #[After]
    protected function removeFixture(): void
    {
        $this->db->exec('DROP TABLE notes');
    }
}

final class HookTest extends TestCase
{
    use DatabaseHooks;

    public static function examples(): iterable
    {
        yield [1];
        yield [2];
        yield [3];
        yield [4];
    }

    #[DataProvider('examples')]
    public function testFixture(int $id): void
    {
        self::assertSame(1, $this->db->exec("INSERT INTO notes VALUES ($id)"));
    }

    public function testManualCallsStayInBody(): void
    {
        $this->removeFixture();
        $this->buildFixture();
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM notes')->fetchColumn());
    }
}
