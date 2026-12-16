<?php

declare(strict_types=1);

namespace Dawdle\Tests;

use mysqli;
use mysqli_sql_exception;
use mysqli_stmt;
use PHPUnit\Framework\TestCase;

/**
 * mysqli against a real MySQL or MariaDB server, through its object and
 * procedural APIs: statements count like PDO's, prepared ones keep their
 * template until they execute, and a reset by hand is a manual reset.
 * The server comes from MYSQL_TEST_HOST, _PORT, _USER, _PASSWORD and _DATABASE.
 */
final class MysqliTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Outside the cases: the drivers still count, the statements do not.
        $db = self::connect();
        $db->query('CREATE TABLE IF NOT EXISTS dawdle_items (id INT PRIMARY KEY, name VARCHAR(32))');
        $db->query("REPLACE INTO dawdle_items VALUES (1, 'canary')");
        $db->query('CREATE TABLE IF NOT EXISTS dawdle_kept (id INT)');
        $db->close();
    }

    private static function connect(): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        return new mysqli((string) getenv('MYSQL_TEST_HOST'), (string) getenv('MYSQL_TEST_USER'),
            (string) getenv('MYSQL_TEST_PASSWORD'), (string) getenv('MYSQL_TEST_DATABASE'), (int) (getenv('MYSQL_TEST_PORT') ?: 3306));
    }

    /** Six queries of one SELECT, then one prepared six times as ORMs do: both repeat. */
    public function testObjectApiRepeatsReads(): void
    {
        $db = self::connect();
        for ($i = 0; $i < 6; ++$i) {
            self::assertSame(1, $db->query('SELECT id FROM dawdle_items WHERE id = 1')->num_rows); // site: query
        }
        for ($i = 0; $i < 6; ++$i) {
            $stmt = $db->prepare('SELECT name FROM dawdle_items WHERE id = ?');
            $id = 1;
            $stmt->bind_param('i', $id);
            self::assertTrue($stmt->execute());
            $stmt->bind_result($name);
            self::assertTrue($stmt->fetch());
            $stmt->close();
        }
        self::assertSame([['id' => 1]], $db->execute_query('SELECT id FROM dawdle_items WHERE id = ?', [1])->fetch_all(MYSQLI_ASSOC));
        self::assertTrue($db->real_query('SELECT 1'));
        $db->store_result()->free();
    }

    /** One statement prepared once and executed six times is one template, read once. */
    public function testProceduralApiPreparesOnce(): void
    {
        $link = mysqli_connect((string) getenv('MYSQL_TEST_HOST'), (string) getenv('MYSQL_TEST_USER'),
            (string) getenv('MYSQL_TEST_PASSWORD'), (string) getenv('MYSQL_TEST_DATABASE'), (int) (getenv('MYSQL_TEST_PORT') ?: 3306));
        $stmt = mysqli_prepare($link, 'SELECT name FROM dawdle_items WHERE id = 1');
        for ($i = 0; $i < 6; ++$i) {
            self::assertTrue(mysqli_stmt_execute($stmt));
            self::assertSame('canary', mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0]);
        }
        self::assertSame(1, mysqli_num_rows(mysqli_query($link, 'SELECT id FROM dawdle_items')));
        mysqli_close($link);
    }

    /** Schema work by hand in the test body, directly and through a prepared statement. */
    public function testManualResetInBody(): void
    {
        $db = self::connect();
        self::assertTrue($db->query('CREATE TABLE IF NOT EXISTS dawdle_scratch (id INT)'));
        $truncate = $db->prepare('TRUNCATE TABLE dawdle_scratch');
        self::assertTrue($truncate->execute());
        self::assertTrue(mysqli_query($db, 'DROP TABLE dawdle_scratch'));
        // PDO beside mysqli: the report names both drivers.
        self::assertSame(1, (int) (new \PDO('sqlite::memory:'))->query('SELECT 1')->fetchColumn());
    }

    /** new mysqli_stmt($link, $sql) prepares like mysqli::prepare(): six of one SELECT repeat it. */
    public function testConstructedStatementsRepeatReads(): void
    {
        $db = self::connect();
        for ($i = 0; $i < 6; ++$i) {
            $stmt = new mysqli_stmt($db, 'SELECT name FROM dawdle_items WHERE id = 1'); // site: construct
            self::assertTrue($stmt->execute());
            $stmt->bind_result($name);
            self::assertTrue($stmt->fetch());
            self::assertSame('canary', $name);
            $stmt->close();
        }
        // Without SQL the constructor only initializes, as stmt_init() does: the prepare() after it is the one Prepare.
        $empty = new mysqli_stmt($db, null);
        self::assertTrue($empty->prepare('SELECT 4'));
        self::assertTrue($empty->execute());
        $empty->close();
    }

    /** Every way a statement starts keeps its own kind, transaction control is no statement, and later results are fetches. */
    public function testStatementLifecycles(): void
    {
        // new mysqli() alone only initializes: real_connect() is the one connection.
        $db = new mysqli();
        self::assertTrue($db->real_connect((string) getenv('MYSQL_TEST_HOST'), (string) getenv('MYSQL_TEST_USER'),
            (string) getenv('MYSQL_TEST_PASSWORD'), (string) getenv('MYSQL_TEST_DATABASE'), (int) (getenv('MYSQL_TEST_PORT') ?: 3306)));
        // A freed TRUNCATE leaves its handle to the next statement, which must not inherit its kind.
        $truncate = $db->prepare('TRUNCATE TABLE dawdle_kept');
        self::assertTrue($truncate->execute());
        $truncate->close();
        unset($truncate);
        $built = new mysqli_stmt($db, 'SELECT 2');
        self::assertTrue($built->execute());
        $built->close();
        unset($built);
        // Initialized, prepared in place and run through mysqli_stmt_execute's alias where it exists.
        $init = mysqli_stmt_init($db);
        self::assertTrue(mysqli_stmt_prepare($init, 'TRUNCATE TABLE dawdle_kept'));
        $execute = function_exists('mysqli_execute') ? 'mysqli_execute' : 'mysqli_stmt_execute';
        self::assertTrue(@$execute($init));
        try {
            $db->stmt_init()->prepare('NOT SQL');
            self::fail('Expected a syntax error');
        } catch (mysqli_sql_exception) {
        }
        self::assertTrue($db->begin_transaction());
        self::assertTrue($db->query('SAVEPOINT dawdle'));
        self::assertTrue($db->query('ROLLBACK TO dawdle'));
        self::assertTrue($db->rollback());
        self::assertTrue($db->multi_query('SELECT 1; SELECT 2'));
        do {
            $result = $db->store_result();
            if ($result) {
                $result->free();
            }
        } while ($db->more_results() && $db->next_result());
        $db->query('SELECT 3', MYSQLI_ASYNC);
        self::assertSame(['3'], $db->reap_async_query()->fetch_row());
    }
}
