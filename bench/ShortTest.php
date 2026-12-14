<?php

declare(strict_types=1);

namespace Dawdle\Bench;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A bounded replay of many short tests; not an application performance claim. */
final class ShortTest extends TestCase
{
    private static PDO $connection;

    public static function setUpBeforeClass(): void
    {
        self::$connection = new PDO('sqlite::memory:');
    }

    public static function inputs(): iterable
    {
        for ($i = 0; $i < 1500; ++$i) {
            yield [$i];
        }
    }

    /** PHPUnit 9 reads the annotation; 10 and later read the attribute.
     * @dataProvider inputs
     */
    #[DataProvider('inputs')]
    public function testSmallQueries(int $key): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $statement = self::$connection->prepare('SELECT ?');
            $statement->execute([$key]);
            self::assertSame($key, (int) $statement->fetchColumn());
        }
    }
}
