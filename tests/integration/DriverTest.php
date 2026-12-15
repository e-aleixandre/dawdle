<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only connections that open name a driver, by the DSN's scheme alone. */
final class DriverTest extends TestCase
{
    public function testScheme(): void
    {
        self::assertSame(1, (int) (new PDO('sqlite::memory:'))->query('SELECT 1')->fetchColumn());
    }

    /** A mysqli connection that fails without an exception, and a mysqli object never connected, name no driver either. */
    public function testUnopenedMysqli(): void
    {
        if (!extension_loaded('mysqli')) {
            self::markTestSkipped('mysqli is not loaded');
        }
        mysqli_report(MYSQLI_REPORT_OFF);
        self::assertFalse(@mysqli_connect('127.0.0.1', 'nobody', 'canary-password', '', 1));
        self::assertInstanceOf(\mysqli::class, new \mysqli());
    }

    /** @return iterable<string, array{string}> */
    public static function unopened(): iterable
    {
        yield 'unknown driver' => ['canary_driver:host=canary-host;dbname=canary'];
        yield 'uri DSN' => ['uri:file:///nonexistent/canary-dsn'];
        yield 'php.ini alias' => ['canary-alias'];
        yield 'no scheme' => [':memory:'];
    }

    /** PHPUnit 9 reads the annotation; 10 and later read the attribute.
     * @dataProvider unopened
     */
    #[DataProvider('unopened')]
    public function testFailedConnectionNamesNothing(string $dsn): void
    {
        $this->expectException(PDOException::class);
        // A uri: DSN also warns that its file is missing.
        @new PDO($dsn);
    }
}
